<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Search\DiscussionSearcher;
use Flarum\Extend;
use Flarum\Flags\Api\Resource\FlagResource;
use Flarum\Post\Filter\PostSearcher;
use Flarum\Post\Post;
use Flarum\Realtime\Extend\Realtime as RealtimeExtend;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\Tags\Access;
use Flarum\Tags\Api;
use Flarum\Tags\AuditIntegration;
use Flarum\Tags\Content;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\Tags\IdWithSlugDriver;
use Flarum\Tags\Listener;
use Flarum\Tags\Post\DiscussionTaggedPost;
use Flarum\Tags\Search\Filter\PostTagFilter;
use Flarum\Tags\Search\Filter\TagFilter;
use Flarum\Tags\Search\FulltextFilter;
use Flarum\Tags\Search\HideHiddenTagsFromAllDiscussionsPage;
use Flarum\Tags\Search\TagSearcher;
use Flarum\Tags\Tag;
use Flarum\Tags\Utf8SlugDriver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->jsDirectory(__DIR__.'/js/dist/forum')
        ->css(__DIR__.'/less/forum.less')
        ->route('/t/{slug}', 'tag', Content\Tag::class)
        ->route('/tags', 'tags', Content\Tags::class),

    (new Extend\Frontend('common'))
        ->jsDirectory(__DIR__.'/js/dist/common'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/less/admin.less'),

    (new Extend\Routes('api'))
        ->post('/tags/order', 'tags.order', Api\Controller\OrderTagsController::class),

    (new Extend\Model(Discussion::class))
        ->belongsToMany('tags', Tag::class, 'discussion_tag'),

    new Extend\ApiResource(Api\Resource\TagResource::class),

    (new Extend\ApiResource(Resource\ForumResource::class))
        ->fields(fn (): array => [
            Schema\Relationship\ToMany::make('tags')
                ->description('The primary tags and the most used secondary tags you can see.')
                ->includable()
                ->get(function ($model, Context $context) {
                    $actor = $context->getActor();

                    return Tag::query()
                        ->where(function ($query): void {
                            $query
                                ->whereNull('parent_id')
                                ->whereNotNull('position');
                        })
                        ->union(
                            Tag::whereVisibleTo($actor)
                                ->whereNull('parent_id')
                                ->whereNull('position')
                                ->orderBy('discussion_count', 'desc')
                                ->limit(4) // We get one more than we need so the "more" link can be shown.
                        )
                        ->whereVisibleTo($actor)
                        ->withStateFor($actor)
                        ->get()
                        ->all();
                }),
            Schema\Boolean::make('canBypassTagCounts')
                ->description('Whether you can start discussions without the required number of tags.')
                ->get(fn ($model, Context $context): bool => $context->getActor()->can('bypassTagCounts')),
        ])
        ->endpoint(Endpoint\Show::class, function (Endpoint\Show $endpoint) {
            return $endpoint->addDefaultInclude(['tags', 'tags.parent']);
        }),

    (new Extend\ApiResource(Resource\PostResource::class))
        ->endpoint(Endpoint\Index::class, function (Endpoint\Index $endpoint) {
            return $endpoint->eagerLoadWhenIncluded(['discussion' => ['discussion.tags']]);
        }),

    (new Extend\ApiResource(Resource\NotificationResource::class))
        ->endpoint(Endpoint\Index::class, function (Endpoint\Index $endpoint) {
            return $endpoint->beforeSerialization((new Api\LoadNotificationDiscussionTags())(...));
        }),

    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-flags', fn (): array => [
            (new Extend\ApiResource(FlagResource::class))
                ->endpoint(Endpoint\Index::class, function (Endpoint\Index $endpoint) {
                    return $endpoint->eagerLoadWhenIncluded(['post.discussion' => ['post.discussion.tags']]);
                }),
        ]),

    (new Extend\ApiResource(Resource\DiscussionResource::class))
        ->fields(Api\DiscussionResourceFields::class)
        ->endpoint(
            [Endpoint\Index::class, Endpoint\Show::class, Endpoint\Create::class],
            function (Endpoint\Index|Endpoint\Show|Endpoint\Create $endpoint) {
                return $endpoint
                    ->addDefaultInclude(['tags', 'tags.parent'])
                    // A request that names its own includes may leave out
                    // `tags.parent`, but each tag's permissions still ask TagPolicy
                    // about its parent: load them together rather than per tag.
                    ->eagerLoadWhenIncluded(['tags' => ['tags.parent']])
                    ->eagerLoadWhere('tags', function (Builder|Relation $query, Context $context): void {
                        /** @var Builder<Tag>|Relation $query */
                        $query->withStateFor($context->getActor());
                    });
            }
        ),

    (new Extend\Settings())
        ->default('slug_driver_'.Tag::class, 'default')
        ->serializeToForum('minPrimaryTags', 'flarum-tags.min_primary_tags')
        ->serializeToForum('maxPrimaryTags', 'flarum-tags.max_primary_tags')
        ->serializeToForum('minSecondaryTags', 'flarum-tags.min_secondary_tags')
        ->serializeToForum('maxSecondaryTags', 'flarum-tags.max_secondary_tags'),

    (new Extend\Policy())
        ->modelPolicy(Discussion::class, Access\DiscussionPolicy::class)
        ->modelPolicy(Tag::class, Access\TagPolicy::class)
        ->globalPolicy(Access\GlobalPolicy::class),

    (new Extend\ModelVisibility(Discussion::class))
        ->scopeAll(Access\ScopeDiscussionVisibilityForAbility::class),

    (new Extend\ModelVisibility(Tag::class))
        ->scope(Access\ScopeTagVisibility::class),

    new Extend\Locales(__DIR__.'/locale'),

    (new Extend\View)
        ->namespace('tags', __DIR__.'/views'),

    (new Extend\Post)
        ->type(DiscussionTaggedPost::class),

    (new Extend\Event())
        ->listen(DiscussionWasTagged::class, Listener\CreatePostWhenTagsAreChanged::class)
        ->subscribe(Listener\UpdateTagMetadata::class),

    (new Extend\SearchDriver(DatabaseSearchDriver::class))
        ->addFilter(PostSearcher::class, PostTagFilter::class)
        ->addFilter(DiscussionSearcher::class, TagFilter::class)
        ->addMutator(DiscussionSearcher::class, HideHiddenTagsFromAllDiscussionsPage::class)
        ->addSearcher(Tag::class, TagSearcher::class)
        ->setFulltext(TagSearcher::class, FulltextFilter::class),

    (new Extend\ModelUrl(Tag::class))
        ->addSlugDriver('default', Utf8SlugDriver::class)
        ->addSlugDriver('id_with_slug', IdWithSlugDriver::class),

    /*
     * Fixes DiscussionTaggedPost showing tags as deleted because they are not loaded in the store.
     * @link https://github.com/flarum/framework/issues/3620#issuecomment-1232911734
     */

    (new Extend\Model(Post::class))
        ->belongsToMany('mentionsTags', Tag::class, 'post_mentions_tag', 'post_id', 'mentions_tag_id')
        // We do not wish to include all `mentionsTags` in the API response,
        // only those related to `discussionTagged` posts.
        ->relationship('eventPostMentionsTags', function (Post $model) {
            return $model->mentionsTags();
        }),

    (new Extend\ApiResource(Resource\PostResource::class))
        ->fields(fn (): array => [
            Schema\Relationship\ToMany::make('eventPostMentionsTags')
                ->type('tags')
                ->includable(),
        ])
        ->endpoint(Endpoint\Index::class, function (Endpoint\Index $endpoint) {
            return $endpoint
                ->addDefaultInclude(['eventPostMentionsTags']);
        }),

    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-realtime', fn (): array => [
            (new RealtimeExtend())
                ->broadcastModelEvent(
                    [DiscussionWasTagged::class],
                    fn ($event) => $event->discussion,
                    fn ($event) => $event->actor,
                    'taggedEvent'
                ),
        ])
        ->whenExtensionEnabled('flarum-audit', fn (): array => [
            (new \Flarum\Audit\Extend\Audit())
                ->group('flarum-tags')
                ->listen(DiscussionWasTagged::class, 'discussion.tagged', fn ($e): array => [
                    'discussion_id' => $e->discussion->id,
                    'old_tags' => \Illuminate\Support\Arr::pluck($e->oldTags, 'slug'),
                    // The event only carries the old tags; query the relation fresh for the
                    // new set rather than reading the (stale, pre-change) preloaded ->tags.
                    'new_tags' => $e->discussion->tags()->pluck('tags.slug')->all(),
                ])
                ->using(new AuditIntegration()),

            // The audit `tag` relationship is only meaningful when tags is present
            // (its key, `tag_id`, comes from the entry's payload).
            (new Extend\Model(\Flarum\Audit\AuditLog::class))
                ->belongsTo('tag', Tag::class, 'tag_id'),
            (new Extend\ApiResource(\Flarum\Audit\Api\Resource\AuditLogResource::class))
                ->fields(fn (): array => [
                    Schema\Relationship\ToOne::make('tag')
                        ->type('tags')
                        ->includable(),
                ])
                ->endpoint(Endpoint\Index::class, fn (Endpoint\Index $endpoint) => $endpoint
                    ->addDefaultInclude(['tag'])
                    ->eagerLoadWhenIncluded([
                        'tag' => ['tag.parent'],
                        'discussion' => ['discussion.tags.parent'],
                        'newDiscussion' => ['newDiscussion.tags.parent'],
                        'post' => ['post.discussion.tags.parent'],
                    ])),
        ])
        ->whenExtensionEnabled('flarum-gdpr', fn (): array => [
            (new Extend\Event())
                ->listen(\Flarum\Gdpr\Events\Erased::class, Listener\RefreshLastPostedDiscussionsAfterErasure::class),
        ]),
];
