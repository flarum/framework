<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Resource;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\Concerns\HasNotificationCounts;
use Flarum\Api\JsonApi;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Bus\Dispatcher;
use Flarum\Discussion\Command\ReadDiscussion;
use Flarum\Discussion\Command\ReadDiscussions;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleting;
use Flarum\Discussion\Event\Saving;
use Flarum\Http\RequestUtil;
use Flarum\Http\SlugManager;
use Flarum\Notification\NotificationScope;
use Flarum\Notification\PostNotificationReader;
use Flarum\Post\Post;
use Flarum\Post\PostRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\EmptyResponse;

/**
 * @extends AbstractDatabaseResource<Discussion>
 */
class DiscussionResource extends AbstractDatabaseResource
{
    use HasNotificationCounts;

    public function __construct(
        protected Dispatcher $bus,
        protected SlugManager $slugManager,
        protected PostRepository $posts,
        protected PostNotificationReader $postNotifications
    ) {
    }

    public function type(): string
    {
        return 'discussions';
    }

    public function model(): string
    {
        return Discussion::class;
    }

    public function scope(Builder $query, \Tobyz\JsonApiServer\Context $context): void
    {
        $query->whereVisibleTo($context->getActor());
    }

    public function find(string $id, \Tobyz\JsonApiServer\Context $context): ?object
    {
        $actor = $context->getActor();

        if (Arr::get($context->request->getQueryParams(), 'bySlug', false)) {
            $discussion = $this->slugManager->forResource(Discussion::class)->fromSlug($id, $actor);
        } else {
            $query = $this->query($context);

            if (! $this->idCanBeKey($query->getModel(), $id)) {
                return null;
            }

            $discussion = $query->findOrFail($id);
        }

        return $discussion;
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make()
                ->authenticated()
                ->can('startDiscussion')
                ->defaultInclude([
                    'user',
                    'lastPostedUser',
                    'firstPost',
                    'lastPost'
                ]),
            Endpoint\Update::make()
                ->authenticated()
                ->meta($this->notificationCounts($this->isMarkingAsRead(...))),
            Endpoint\Delete::make()
                ->authenticated()
                ->can('delete'),
            Endpoint\Show::make()
                ->defaultInclude([
                    'user',
                    'user.groups',
                    'lastPostedUser',
                    'lastPostedUser.groups',
                    'firstPost',
                    'firstPost.discussion',
                    'firstPost.user',
                    'firstPost.user.groups',
                    'firstPost.editedUser',
                    'firstPost.hiddenUser',
                    'lastPost'
                ])
                ->eagerLoad(['state', 'user.groups', 'lastPostedUser.groups', 'firstPost.user.groups'])
                // Saving lastReadPostNumber again reads them.
                ->meta([
                    Schema\Boolean::make('hasUnreadPostNotifications')
                        ->visible(fn (Discussion $discussion): bool => $discussion->state !== null)
                        ->get(fn (Discussion $discussion, Context $context): bool => $context->getActor()->getUnreadNotificationCount() > 0
                            && $this->postNotifications->hasUnread($context->getActor(), $discussion->state)),
                ]),
            Endpoint\Index::make()
                ->defaultInclude([
                    'user',
                    // Serialised from the relation eager-loaded below, so this
                    // costs no extra queries. Without it a user arrives with no
                    // groups, which means no badges — and the frontend keeps
                    // that record, so their profile stays badge-less until the
                    // page is reloaded.
                    'user.groups',
                    'lastPostedUser',
                    'lastPostedUser.groups',
                    'mostRelevantPost',
                    'mostRelevantPost.user',
                    'mostRelevantPost.user.groups'
                ])
                ->defaultSort('-lastPostedAt')
                ->eagerLoad(['state', 'user.groups', 'lastPostedUser.groups', 'mostRelevantPost.user.groups'])
                ->paginate(),
            // Marks as read whichever discussions the `filter` parameter
            // matches, the same way the index endpoint reads it — so "mark all
            // as read" means what the list in front of the reader shows, and
            // not the whole forum, whenever that list is a filtered one.
            Endpoint\Endpoint::make('read')
                ->route('POST', '/read')
                ->authenticated()
                ->action(function (Context $context): void {
                    $this->bus->dispatch(
                        new ReadDiscussions(
                            $context->getActor(),
                            RequestUtil::extractFilter($context->request)
                        )
                    );
                })
                ->response(fn (): EmptyResponse => new EmptyResponse(204)),
        ];
    }

    protected function isMarkingAsRead(?object $model, Context $context): bool
    {
        return Arr::get($context->body(), 'data.attributes.lastReadPostNumber') > 0;
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('title')
                ->requiredOnCreate()
                ->rule('filled', fn (Context $context): bool => $context->updating())
                ->writable(function (Discussion $discussion, Context $context): bool {
                    return $context->creating()
                        || $context->getActor()->can('rename', $discussion);
                })
                ->set(function (Discussion $discussion, string $value, Context $context): void {
                    // On update, route through `rename()` so that `Renamed`
                    // fires — the listener creates the `discussionRenamed`
                    // event post and dispatches notifications. The default
                    // attribute setter would silently skip both.
                    if ($context->updating()) {
                        $discussion->rename($value);
                    } else {
                        $discussion->title = $value;
                    }
                })
                ->minLength(3)
                ->maxLength(80),
            Schema\Str::make('content')
                ->description('Write-only: the first post, in the forum\'s input format (Markdown or BBCode, as enabled). Required when creating.')
                ->writableOnCreate()
                ->requiredOnCreate()
                ->visible(false)
                ->maxLength(63000)
                // set nothing...
                ->set(fn (): null => null),
            Schema\Str::make('slug')
                ->description('The slug used in the discussion\'s forum URL.')
                ->get(function (Discussion $discussion): string {
                    return $this->slugManager->forResource(Discussion::class)->toSlug($discussion);
                }),
            Schema\Integer::make('commentCount')
                ->description('Number of visible comment posts, including the first post.'),
            Schema\Integer::make('participantCount')
                ->description('Number of distinct users who have posted a comment.'),
            Schema\DateTime::make('createdAt'),
            Schema\DateTime::make('lastPostedAt')
                ->description('When the latest post was made.'),
            Schema\Integer::make('lastPostNumber')
                ->description('Number of the latest post. Post numbers increase within a discussion and can have gaps.'),
            Schema\Boolean::make('canReply')
                ->get(function (Discussion $discussion, Context $context): bool {
                    return $context->getActor()->can('reply', $discussion);
                }),
            Schema\Boolean::make('canRename')
                ->get(function (Discussion $discussion, Context $context): bool {
                    return $context->getActor()->can('rename', $discussion);
                }),
            Schema\Boolean::make('canDelete')
                ->get(function (Discussion $discussion, Context $context): bool {
                    return $context->getActor()->can('delete', $discussion);
                }),
            Schema\Boolean::make('canHide')
                ->get(function (Discussion $discussion, Context $context): bool {
                    return $context->getActor()->can('hide', $discussion);
                }),
            Schema\Boolean::make('isHidden')
                ->description('Whether the discussion is hidden (soft-deleted). Set to true to hide it, false to restore it.')
                ->visible(fn (Discussion $discussion): bool => $discussion->hidden_at !== null)
                ->writable(function (Discussion $discussion, Context $context): bool {
                    return $context->updating()
                        && $context->getActor()->can('hide', $discussion);
                })
                ->set(function (Discussion $discussion, bool $value, Context $context): void {
                    if ($value) {
                        $discussion->hide($context->getActor());
                    } else {
                        $discussion->restore();
                    }
                }),
            Schema\DateTime::make('hiddenAt')
                ->visible(fn (Discussion $discussion): bool => $discussion->hidden_at !== null),
            Schema\DateTime::make('lastReadAt')
                ->description('When you last read the discussion. Only present for signed-in users.')
                ->visible(fn (Discussion $discussion): bool => $discussion->state !== null)
                ->get(function (Discussion $discussion) {
                    return $discussion->state->last_read_at;
                }),
            Schema\Integer::make('lastReadPostNumber')
                ->description('Number of the last post you have read. Set it to mark the discussion as read up to that post, along with your notifications about the posts up to there.')
                ->visible(fn (Discussion $discussion): bool => $discussion->state !== null)
                ->get(function (Discussion $discussion) {
                    return $discussion->state?->last_read_post_number;
                })
                ->writable(function (Discussion $discussion, Context $context): bool {
                    return $context->updating();
                })
                ->set(function (Discussion $discussion, int $value, Context $context): void {
                    if ($value) {
                        $discussion->afterSave(function (Discussion $discussion) use ($value, $context): void {
                            $this->bus->dispatch(
                                new ReadDiscussion($discussion->id, $context->getActor(), $value)
                            );
                        });
                    }
                }),

            Schema\Relationship\ToOne::make('user')
                ->description('The user who started the discussion.')
                ->writableOnCreate()
                ->includable(),
            Schema\Relationship\ToOne::make('firstPost')
                ->includable()
                ->inverse('discussion')
                ->type('posts'),
            Schema\Relationship\ToOne::make('lastPostedUser')
                ->description('The author of the latest post.')
                ->includable()
                ->type('users'),
            Schema\Relationship\ToOne::make('lastPost')
                ->includable()
                ->inverse('discussion')
                ->type('posts'),
            Schema\Relationship\ToMany::make('posts')
                ->description('IDs of the posts you can see, linked only on a single discussion. Read the posts themselves through the posts type with filter[discussion].')
                ->withLinkage(function (Context $context): bool {
                    return $context->showing(self::class)
                        || $context->creating(self::class)
                        || $context->updating(self::class)
                        || $context->creating(PostResource::class);
                })
                ->get(function (Discussion $discussion, Context $context) {
                    // @todo: the ID query is now cheap, but the full ID list still bloats the
                    //        payload on huge discussions. Refactoring the frontend to work from
                    //        a post count + windowed fetches (percentage-based scrubber) would
                    //        let us drop the linkage entirely.

                    // This runs on every discussion view and scans every post
                    // of the discussion, so it uses the single-discussion
                    // visibility fast path (the actor's access to the
                    // discussion itself was already established by this
                    // endpoint) and skips Eloquent hydration: only ids leave
                    // the database, and the serializer needs no more than
                    // id-carrying Post instances for the linkage.
                    $prototype = new Post();
                    $prototype->exists = true;

                    return $discussion->posts()
                        ->whereVisibleToInDiscussion($context->getActor(), $discussion)
                        ->orderBy('posts.number')
                        ->toBase()
                        ->pluck('posts.id')
                        ->map(function ($id) use ($prototype) {
                            $post = clone $prototype;
                            $post->setRawAttributes(['id' => $id], true);

                            return $post;
                        })
                        ->all();
                }),
            Schema\Relationship\ToOne::make('mostRelevantPost')
                ->description('The post that best matches the search query. Only present when listing.')
                ->visible(fn (Discussion $model, Context $context): bool => $context->listing())
                ->includable()
                ->inverse('discussion')
                ->type('posts'),
            Schema\Relationship\ToOne::make('hideUser')
                ->description('The user who hid the discussion.')
                ->type('users'),
        ];
    }

    public function sorts(): array
    {
        return [
            SortColumn::make('lastPostedAt')
                ->descendingAlias('latest'),
            SortColumn::make('commentCount')
                ->descendingAlias('top'),
            SortColumn::make('createdAt')
                ->ascendingAlias('oldest')
                ->descendingAlias('newest'),
            SortColumn::make('title')
                ->ascendingAlias('az')
                ->descendingAlias('za'),
        ];
    }

    public function createAction(object $model, \Tobyz\JsonApiServer\Context $context): object
    {
        return NotificationScope::run(fn () => parent::createAction($model, $context));
    }

    /** @param Discussion $model */
    public function creating(object $model, \Tobyz\JsonApiServer\Context $context): ?object
    {
        return Discussion::start(null, $context->getActor(), $model);
    }

    /** @param Discussion $model */
    public function created(object $model, \Tobyz\JsonApiServer\Context $context): ?object
    {
        $actor = $context->getActor();

        if ($actor->exists) {
            $this->bus->dispatch(
                new ReadDiscussion($model->id, $actor, 1)
            );
        }

        return $model;
    }

    /** @param Discussion $model */
    protected function saveModel(Model $model, \Tobyz\JsonApiServer\Context $context): void
    {
        if ($context->creating()) {
            $model->newQuery()->getConnection()->transaction(function () use ($model, $context): void {
                $model->save();

                /** @var JsonApi $api */
                $api = $context->api;

                // Now that the discussion has been created, we can add the first post.
                // We will do this by running the PostReply command.
                /** @var Post $post */
                $post = $api->forResource(PostResource::class)
                    ->forEndpoint('create')
                    ->withRequest($context->request)
                    ->process([
                        'data' => [
                            'attributes' => [
                                'content' => Arr::get($context->body(), 'data.attributes.content'),
                            ],
                            'relationships' => [
                                'discussion' => [
                                    'data' => [
                                        'type' => 'discussions',
                                        'id' => (string) $model->id,
                                    ],
                                ],
                            ],
                        ],
                    ], ['isFirstPost' => true]);

                // Before we dispatch events, refresh our discussion instance's
                // attributes as posting the reply will have changed some of them (e.g.
                // last_time.)
                $model->setRawAttributes($post->discussion->getAttributes(), true);
                $model->setFirstPost($post);
                $model->setLastPost($post);

                $model->save();
            });
        }

        parent::saveModel($model, $context);
    }

    /** @param Discussion $model */
    public function deleteAction(object $model, \Tobyz\JsonApiServer\Context $context): void
    {
        $model->withDeletionLock(function (?Discussion $current) use ($model, $context): void {
            if ($current) {
                $actor = $context->getActor();
                $actor->assertCan('delete', $current);
                $actor->assertPermission($current->newQuery()->whereKey($current->id)->whereVisibleTo($actor)->exists());

                $model->setRawAttributes($current->getAttributes(), true);
                $model->setRelations($current->getRelations());

                parent::deleteAction($model, $context);
            }
        });
    }

    /** @param Discussion $model */
    protected function dispatchDeleteEvents(object $model, \Tobyz\JsonApiServer\Context $context): void
    {
        $model->getConnection()->afterCommit(fn () => parent::dispatchDeleteEvents($model, $context));
    }

    /** @param Discussion $model */
    public function deleting(object $model, \Tobyz\JsonApiServer\Context $context): void
    {
        $this->events->dispatch(
            new Deleting($model, $context->getActor(), [])
        );
    }

    public function saving(object $model, \Tobyz\JsonApiServer\Context $context): ?object
    {
        $this->events->dispatch(
            new Saving($model, $context->getActor(), Arr::get($context->body(), 'data', []))
        );

        return $model;
    }
}
