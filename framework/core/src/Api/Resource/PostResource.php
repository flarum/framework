<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Resource;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\Concerns\HasNotificationCounts;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Flarum\Bus\Dispatcher;
use Flarum\Discussion\Command\ReadDiscussion;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\DiscussionMetadataUpdater;
use Flarum\Discussion\Event\Deleting as DiscussionDeleting;
use Flarum\Foundation\ErrorHandling\LogReporter;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\NotificationScope;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Deleted;
use Flarum\Post\Event\Deleting;
use Flarum\Post\Event\Saving;
use Flarum\Post\Post;
use Flarum\Post\PostRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Tobyz\JsonApiServer\Exception\BadRequestException;
use Tobyz\JsonApiServer\Exception\ConflictException;

/**
 * @extends AbstractDatabaseResource<Post>
 */
class PostResource extends AbstractDatabaseResource
{
    use HasNotificationCounts;

    public static int $defaultLimit = 20;

    public function __construct(
        protected PostRepository $posts,
        protected TranslatorInterface $translator,
        protected LogReporter $log,
        protected Dispatcher $bus
    ) {
    }

    public function type(): string
    {
        return 'posts';
    }

    public function model(): string
    {
        return Post::class;
    }

    public function scope(Builder $query, \Tobyz\JsonApiServer\Context $context): void
    {
        $query->whereVisibleTo($context->getActor());
    }

    /** @inheritDoc */
    public function newModel(\Tobyz\JsonApiServer\Context $context): object
    {
        if ($context->creating(self::class)) {
            $post = new CommentPost();

            $post->user_id = $context->getActor()->id;
            $post->ip_address = $context->request->getAttribute('ipAddress');

            if ($source = RequestUtil::getPostSource($context->request)) {
                $post->created_via = $source->key;
                $post->created_via_name = $source->storedName();
            }

            return $post;
        }

        return parent::newModel($context);
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Create::make()
                ->authenticated()
                ->visible(function (Context $context): bool {
                    // Not Arr::get(): a key with dots in it would win over the
                    // relationship the post is saved with.
                    $discussionId = (int) ($context->body()['data']['relationships']['discussion']['data']['id'] ?? null);

                    // Make sure the user has permission to reply to this discussion. First,
                    // make sure the discussion exists and that the user has permission to
                    // view it; if not, fail with a ModelNotFound exception so we don't give
                    // away the existence of the discussion. If the user is allowed to view
                    // it, check if they have permission to reply.
                    $discussion = Discussion::query()
                        ->whereVisibleTo($context->getActor())
                        ->findOrFail($discussionId);

                    // If this is the first post in the discussion, it's technically not a
                    // "reply", so we won't check for that permission.
                    if (! $context->internal('isFirstPost')) {
                        return $context->getActor()->can('reply', $discussion);
                    }

                    return true;
                })
                ->defaultInclude([
                    'user',
                    'discussion',
                    'discussion.lastPostedUser'
                ])
                ->meta($this->notificationCounts()),
            Endpoint\Update::make()
                ->authenticated()
                ->defaultInclude([
                    'editedUser',
                    'discussion'
                ]),
            Endpoint\Delete::make()
                ->authenticated()
                ->can('delete'),
            Endpoint\Show::make()
                ->defaultInclude([
                    'user',
                    'user.groups',
                    'editedUser',
                    'hiddenUser',
                    'discussion'
                ])
                ->eagerLoad(['user.groups', 'discussion.state']),
            Endpoint\Index::make()
                ->extractOffset(function (Context $context, array $defaultExtracts): int {
                    $queryParams = $context->request->getQueryParams();
                    $near = intval(Arr::get($queryParams, 'page.near'));

                    if ($near > 1) {
                        $sort = $defaultExtracts['sort'];
                        $filter = $defaultExtracts['filter'];

                        if (count($filter) > 1 || ! isset($filter['discussion']) || ($sort && $sort !== ['number' => 'asc'])) {
                            throw new BadRequestException(
                                'You can only use page[near] with filter[discussion] and the default sort order'
                            );
                        }

                        $limit = $defaultExtracts['limit'];
                        $index = $this->posts->getIndexForNumber((int) $filter['discussion'], $near, $context->getActor());

                        return max(0, $index - $limit / 2);
                    }

                    return $defaultExtracts['offset'];
                })
                ->defaultInclude([
                    'user',
                    'user.groups',
                    'editedUser',
                    'hiddenUser',
                    'discussion'
                ])
                ->eagerLoad(['user.groups', 'discussion.state'])
                ->eagerLoadWhenIncluded(['editedUser' => ['editedUser.groups'], 'hiddenUser' => ['hiddenUser.groups']])
                ->defaultSort('number')
                ->paginate(static::$defaultLimit),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Integer::make('number')
                ->description('Position of the post in its discussion, from 1. Numbers can have gaps.'),
            Schema\DateTime::make('createdAt')
                ->writable(function (Post $post, Context $context): bool {
                    return $context->creating()
                        && $context->getActor()->isAdmin();
                })
                ->default(fn () => Carbon::now()),
            Schema\Str::make('contentType')
                ->description('The post type: comment for user content, or an event type such as discussionRenamed.')
                ->property('type'),

            Schema\Str::make('content')
                ->description('For comments, the source in the forum\'s input format (Markdown or BBCode, as enabled), shown only to those who can edit the post. For event posts, the event data.')
                ->requiredOnCreate()
                ->rule('filled', fn (Context $context): bool => $context->updating())
                ->writable(function (Post $post, Context $context): bool {
                    return $context->creating() || (
                        $post instanceof CommentPost
                        && $context->updating()
                        && $context->getActor()->can('edit', $post)
                    );
                })
                ->maxLength(63000) // 65535 is without the text formatter XML generated after parsing. So we use 63000 to try being safer.
                ->visible(function (Post $post, Context $context): bool {
                    return ! ($post instanceof CommentPost)
                        || $context->getActor()->can('edit', $post);
                })
                ->set(function (Post $post, string $value, Context $context): void {
                    if ($post instanceof CommentPost) {
                        if ($context->creating()) {
                            $post->setContentAttribute($value, $context->getActor());
                        } elseif ($context->updating()) {
                            $post->revise($value, $context->getActor());
                        }
                    }
                })
                ->serialize(function (null|string|array $value, Context $context) {
                    /**
                     * Prevent the string type from trying to convert array content (for event posts) to a string.
                     * @var Schema\Str $field
                     */
                    $field = $context->field;
                    $field->type = null;

                    return $value;
                }),
            Schema\Str::make('contentHtml')
                ->description('The comment rendered as HTML.')
                ->visible(function (Post $post): bool {
                    return $post instanceof CommentPost;
                })
                ->get(function (CommentPost $post, Context $context) {
                    try {
                        $rendered = $post->formatContent($context->request);
                        $post->setAttribute('renderFailed', false);
                    } catch (\Exception $e) {
                        $rendered = $this->translator->trans('core.lib.error.render_failed_message');
                        $this->log->report($e);
                        $post->setAttribute('renderFailed', true);
                    }

                    return $rendered;
                }),
            Schema\Boolean::make('renderFailed')
                ->description('Whether rendering the comment failed; contentHtml then holds an error message.')
                ->visible(function (Post $post): bool {
                    return $post instanceof CommentPost;
                }),

            Schema\Str::make('ipAddress')
                ->description('The IP address the post was made from. Only visible to those allowed to view IP addresses.')
                ->visible(function (Post $post, Context $context): bool {
                    return $post instanceof CommentPost
                        && $context->getActor()->can('viewIps', $post);
                }),
            Schema\Str::make('source')
                ->description('How the post was made when not in the forum\'s own interface, such as `api`; null otherwise. Set by the server. Only visible to those allowed to view how posts were made.')
                ->nullable()
                ->property('created_via')
                ->visible(fn (Post $post, Context $context): bool => $post instanceof CommentPost && $context->getActor()->can('viewPostSource')),
            Schema\Str::make('sourceName')
                ->description('The name shown after "via" for the post\'s source, such as an application\'s name, or null to use the source\'s own label. Only visible to those allowed to view how posts were made.')
                ->nullable()
                ->property('created_via_name')
                ->visible(fn (Post $post, Context $context): bool => $post instanceof CommentPost && $context->getActor()->can('viewPostSource')),
            Schema\DateTime::make('editedAt')
                ->description('When the post was last edited, or null if it never was.'),
            Schema\Boolean::make('isHidden')
                ->description('Whether the post is hidden (soft-deleted). Set to true to hide it, false to restore it.')
                ->visible(fn (Post $post): bool => $post->hidden_at !== null)
                ->writable(function (Post $post, Context $context): bool {
                    return $context->updating()
                        && $context->getActor()->can('hide', $post);
                })
                ->set(function (Post $post, bool $value, Context $context): void {
                    if ($post instanceof CommentPost) {
                        if ($value) {
                            $post->hide($context->getActor());
                        } else {
                            $post->restore();
                        }
                    }
                }),
            Schema\DateTime::make('hiddenAt')
                ->visible(fn (Post $post): bool => $post->hidden_at !== null),

            Schema\Boolean::make('canEdit')
                ->get(fn (Post $post, Context $context): bool => $context->getActor()->can('edit', $post)),
            Schema\Boolean::make('canDelete')
                ->get(fn (Post $post, Context $context): bool => $context->getActor()->can('delete', $post)),
            Schema\Boolean::make('canHide')
                ->get(fn (Post $post, Context $context): bool => $context->getActor()->can('hide', $post)),

            Schema\Relationship\ToOne::make('user')
                ->includable(),
            Schema\Relationship\ToOne::make('discussion')
                ->description('The discussion the post is in. Required when creating a post (a reply).')
                ->includable()
                ->writableOnCreate(),
            Schema\Relationship\ToOne::make('editedUser')
                ->description('The user who last edited the post.')
                ->type('users')
                ->includable(),
            Schema\Relationship\ToOne::make('hiddenUser')
                ->description('The user who hid the post.')
                ->type('users')
                ->includable(),
        ];
    }

    public function sorts(): array
    {
        return [
            SortColumn::make('number'),
            SortColumn::make('createdAt')
                ->ascendingAlias('oldest')
                ->descendingAlias('newest'),
        ];
    }

    public function createAction(object $model, \Tobyz\JsonApiServer\Context $context): object
    {
        // A first post's notifications and its discussion's are one action.
        if ($context instanceof Context && $context->internal('isFirstPost') && NotificationScope::current() !== null) {
            return parent::createAction($model, $context);
        }

        return NotificationScope::run(fn () => parent::createAction($model, $context));
    }

    public function updateAction(object $model, \Tobyz\JsonApiServer\Context $context): object
    {
        return NotificationScope::run(fn () => parent::updateAction($model, $context));
    }

    /** @param Post $model */
    public function created(object $model, \Tobyz\JsonApiServer\Context $context): ?object
    {
        $actor = $context->getActor();

        // After replying, we assume that the user has seen all of the posts
        // in the discussion; thus, we will mark the discussion as read if
        // they are logged in.
        if ($actor->exists) {
            $this->bus->dispatch(
                new ReadDiscussion($model->discussion_id, $actor, $model->number)
            );
        }

        return $model;
    }

    /** @param Post $model */
    public function deleteAction(object $model, \Tobyz\JsonApiServer\Context $context): void
    {
        $discussion = $model->discussion;
        $movedMessage = 'The post moved while the deletion was in progress.';

        if ($discussion) {
            $discussion->withDeletionLock(function (?Discussion $locked) use ($model, $context, $movedMessage): void {
                $post = $model->newQuery()->lockForUpdate()->find($model->id);
                if (! $post) {
                    return;
                }

                if (! $locked || $post->discussion_id !== $locked->id) {
                    throw new ConflictException($movedMessage);
                }

                $actor = $context->getActor();
                $post->setRelation('discussion', $locked);
                $actor->assertCan('delete', $post);
                $actor->assertPermission($post->isVisibleTo($actor));

                $model->setRawAttributes($post->getAttributes(), true);
                $model->setRelations($post->getRelations());

                parent::deleteAction($model, $context);
            });
        } elseif ($model->newQuery()->whereKey($model->id)->exists()) {
            throw new ConflictException($movedMessage);
        }
    }

    /** @param Post $model */
    protected function dispatchDeleteEvents(object $model, \Tobyz\JsonApiServer\Context $context): void
    {
        foreach ($model->releaseEvents() as $event) {
            if ($event instanceof Deleted) {
                $event->actor ??= $context->getActor();
                resolve(DiscussionMetadataUpdater::class)->updateAfterPostDeletion($event);
            }

            $model->raise($event);
        }

        $model->getConnection()->afterCommit(fn () => parent::dispatchDeleteEvents($model, $context));
    }

    /** @param Post $model */
    public function deleting(object $model, \Tobyz\JsonApiServer\Context $context): void
    {
        $actor = $context->getActor();
        $discussion = $model->discussion;

        if ($discussion->posts()->where('posts.id', '!=', $model->id)->doesntExist()) {
            $this->events->dispatch(new DiscussionDeleting($discussion, $actor));
        }

        $this->events->dispatch(new Deleting($model, $actor, []));
    }

    public function saving(object $model, \Tobyz\JsonApiServer\Context $context): ?object
    {
        $this->events->dispatch(
            new Saving($model, $context->getActor(), Arr::get($context->body(), 'data', []))
        );

        return $model;
    }
}
