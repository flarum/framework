<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Api\Endpoint;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\GroupResource;
use Flarum\Api\Resource\PostResource;
use Flarum\Api\Schema\Relationship\ToMany;
use Flarum\Api\Schema\Relationship\ToOne;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tobyz\JsonApiServer\Context;
use Tobyz\JsonApiServer\Resource\Collection;

/**
 * Related models are scoped by the resource that represents them, whichever way
 * the relationship names it and whether an endpoint eager loads the relation or
 * the serializer does.
 */
class RelatedResourceScopeTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $now = Carbon::now()->toDateTimeString();

        // `title` and `last_post_number` stand in for the type and ID columns
        // of a polymorphic relation.
        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Shown', 'name_plural' => 'Shown', 'is_hidden' => 0],
                ['id' => 11, 'name_singular' => 'Hidden', 'name_plural' => 'Hidden', 'is_hidden' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => Post::class, 'last_post_number' => 1, 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => 1, 'comment_count' => 1],
                ['id' => 2, 'title' => Post::class, 'last_post_number' => 2, 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => 1, 'comment_count' => 1],
                ['id' => 3, 'title' => Group::class, 'last_post_number' => 10, 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => 1, 'comment_count' => 1],
                ['id' => 4, 'title' => Group::class, 'last_post_number' => 11, 'created_at' => $now, 'last_posted_at' => $now, 'user_id' => 1, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => $now, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>a</p></t>'],
                ['id' => 2, 'number' => 2, 'discussion_id' => 1, 'created_at' => $now, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>b</p></t>', 'hidden_at' => $now],
                ['id' => 3, 'number' => 3, 'discussion_id' => 1, 'created_at' => $now, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>c</p></t>'],
            ],
        ]);

        $this->extend(
            (new Extend\Model(Discussion::class))
                ->relationship('subject', fn (Discussion $discussion) => $discussion->morphTo('subject', 'title', 'last_post_number'))
                ->relationship('constrainedSubject', fn (Discussion $discussion) => $discussion
                    ->morphTo('constrainedSubject', 'title', 'last_post_number')
                    ->constrain([Post::class => fn ($query) => $query->where('number', '>', 1)]))
                ->hasMany('replies', Post::class, 'discussion_id')
                ->hasMany('commentReplies', CommentPost::class, 'discussion_id')
        );
    }

    /**
     * @return array<string, array{string|string[], bool}>
     */
    public static function loads(): array
    {
        return [
            'resource types, loaded by the serializer' => [['groups', 'posts'], false],
            'resource types, eager loaded' => [['groups', 'posts'], true],
            'named collection, loaded by the serializer' => ['activity', false],
            'named collection, eager loaded' => ['activity', true],
        ];
    }

    #[Test]
    #[DataProvider('loads')]
    public function a_polymorphic_relationship_applies_the_scope_of_each_resource(string|array $collection, bool $eager)
    {
        $this->field(ToOne::make('subject')->collection($collection), $eager);

        $this->assertIncluded(['posts:1', 'groups:10'], 'subject');
    }

    #[Test]
    #[DataProvider('loads')]
    public function a_to_many_relationship_applies_the_scope_of_its_model(string|array $collection, bool $eager)
    {
        $this->field(ToMany::make('replies')->collection($collection), $eager);

        $this->assertIncluded(['posts:1', 'posts:3'], 'replies');
    }

    #[Test]
    #[DataProvider('loads')]
    public function the_scope_applies_to_models_extending_that_of_the_resource(string|array $collection, bool $eager)
    {
        $this->field(ToOne::make('subject')->collection($collection), $eager);
        $this->field(ToMany::make('commentReplies')->collection($collection), $eager);

        $this->app();
        Discussion::query()->where('title', Post::class)->update(['title' => CommentPost::class]);

        $this->assertIncluded(['posts:1', 'groups:10'], 'subject');
        $this->assertIncluded(['posts:1', 'posts:3'], 'commentReplies');
    }

    #[Test]
    #[DataProvider('loads')]
    public function a_polymorphic_relationship_keeps_the_constraints_of_the_model(string|array $collection, bool $eager)
    {
        $this->field(ToOne::make('constrainedSubject')->collection($collection), $eager);

        $this->assertIncluded(['groups:10'], 'constrainedSubject');
    }

    #[Test]
    #[DataProvider('loaders')]
    public function models_no_listed_resource_represents_are_not_loaded(bool $eager)
    {
        $this->field(ToOne::make('subject')->collection('posts'), $eager);

        $this->assertIncluded(['posts:1'], 'subject');
    }

    #[Test]
    #[DataProvider('loaders')]
    public function the_scope_is_that_of_the_resource_representing_the_model(bool $eager)
    {
        $this->extend(new Extend\ApiResource(UnscopedCommentResource::class));
        $this->field(ToMany::make('commentReplies')->collection(['posts', 'unscoped-comments']), $eager);

        $this->assertIncluded(['posts:1', 'posts:3'], 'commentReplies');
    }

    #[Test]
    #[DataProvider('loaders')]
    public function a_relationship_loading_a_parent_class_applies_the_scope_of_the_resource(bool $eager)
    {
        $this->extend(new Extend\ApiResource(FirstCommentResource::class));
        $this->field(ToMany::make('replies')->collection(['groups', 'first-comments']), $eager);

        $this->assertIncluded(['first-comments:1'], 'replies');
    }

    #[Test]
    #[DataProvider('loaders')]
    public function a_relationship_named_by_resource_class_is_scoped(bool $eager)
    {
        $this->field(ToMany::make('replies')->collection(PostResource::class), $eager);

        $this->assertIncluded(['posts:1', 'posts:3'], 'replies');
    }

    #[Test]
    #[DataProvider('collections')]
    public function relations_beneath_a_polymorphic_relationship_are_scoped(string|array $collection)
    {
        $this->field(ToOne::make('subject')->collection(is_string($collection) ? 'mixed' : ['posts', 'discussions']));
        $this->field(ToMany::make('replies')->collection($collection));
        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Endpoint\Show::class, fn (Endpoint\Show $endpoint) => $endpoint->eagerLoad('subject.replies'))
        );

        $this->app();
        Discussion::query()->where('id', 4)->update(['title' => Discussion::class, 'last_post_number' => 1]);

        $this->assertIncluded(['discussions:1', 'posts:1', 'posts:3'], 'subject,subject.replies', '/api/discussions/4');
    }

    #[Test]
    #[DataProvider('collections')]
    public function a_relationship_scope_applies_to_every_type(string|array $collection)
    {
        $this->field(ToOne::make('subject')->collection($collection)->scope(fn ($query) => $query->whereNotIn('id', [1, 10])));

        $this->assertIncluded([], 'subject');
    }

    #[Test]
    #[DataProvider('collections')]
    public function a_relationship_scope_is_combined_with_the_resource_scope(string|array $collection)
    {
        $scope = fn ($query) => $query->whereIn('id', [2, 11])->orWhereIn('id', [1, 2, 10, 11]);

        $this->field(ToOne::make('subject')->collection($collection)->scope($scope));
        $this->field(ToMany::make('replies')->collection($collection)->scope($scope));

        $this->assertIncluded(['posts:1', 'groups:10'], 'subject');
        $this->assertIncluded(['posts:1'], 'replies');
    }

    #[Test]
    #[DataProvider('collections')]
    public function an_eager_load_constraint_is_combined_with_the_resource_scope(string|array $collection)
    {
        $this->field(ToOne::make('subject')->collection($collection));
        $this->field(ToMany::make('replies')->collection($collection));
        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Endpoint\Index::class, fn (Endpoint\Index $endpoint) => $endpoint
                    ->eagerLoadWhere('subject', fn ($query) => $query->constrain([Post::class => fn ($query) => $query->where('id', 2)->orWhereIn('id', [1, 2])]))
                    ->eagerLoadWhere('replies', fn ($query) => $query->where('id', 2)->orWhereIn('id', [1, 2])))
        );

        $this->assertIncluded(['posts:1', 'groups:10'], 'subject');
        $this->assertIncluded(['posts:1'], 'replies');
    }

    #[Test]
    #[DataProvider('constraints')]
    public function constraints_are_grouped_apart_from_the_resource_scope(string $constraint, bool $eager)
    {
        $constraint = match ($constraint) {
            'starting with or' => fn ($query) => $query->orWhereIn('id', [1, 2, 10, 11]),
            'raw or' => fn ($query) => $query->whereRaw('id in (1, 10) or id in (2, 11)'),
            // Eloquent regroups all the conditions there are by then.
            'or before a local scope' => function ($query): void {
                $query->whereIn('id', [1, 10])->orWhereIn('id', [2, 11]);
                (fn () => $this->callScope(fn ($query) => $query->whereNotNull('id')))->call($query->getQuery());
            },
        };

        foreach ([ToOne::make('subject'), ToMany::make('replies')] as $field) {
            $this->field($field->collection('activity')->scope($eager ? null : $constraint));

            if ($eager) {
                $this->extend(
                    (new Extend\ApiResource(DiscussionResource::class))
                        ->endpoint(Endpoint\Index::class, fn (Endpoint\Index $endpoint) => $endpoint->eagerLoadWhere($field->name, $constraint))
                );
            }
        }

        $this->assertIncluded(['posts:1', 'groups:10'], 'subject');
        $this->assertIncluded(['posts:1'], 'replies');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function constraints(): iterable
    {
        foreach (['starting with or', 'raw or', 'or before a local scope'] as $constraint) {
            yield "$constraint, loaded by the serializer" => [$constraint, false];
            yield "$constraint, eager loaded" => [$constraint, true];
        }
    }

    #[Test]
    #[DataProvider('loaders')]
    public function a_collection_may_name_its_resources_by_class(bool $eager)
    {
        $this->field(ToMany::make('replies')->collection('by-class'), $eager);

        $this->assertIncluded(['posts:1', 'posts:3'], 'replies');
    }

    #[Test]
    #[DataProvider('loaders')]
    public function a_resource_that_depends_on_the_record_is_scoped(bool $eager)
    {
        $this->extend(new Extend\ApiResource(CommentTypeResource::class));
        $this->field(ToMany::make('replies')->collection(['groups', 'comment-type']), $eager);

        $this->assertIncluded(['comment-type:1'], 'replies');
    }

    /**
     * The second `linked` is loaded by the serializer, with what is eager
     * loaded beneath the first.
     */
    #[Test]
    public function relations_beneath_a_relationship_loading_a_parent_class_are_scoped()
    {
        $this->extend(
            new Extend\ApiResource(FirstCommentResource::class),
            (new Extend\Model(Discussion::class))->belongsTo('linked', Discussion::class, 'last_post_number'),
            (new Extend\Model(Post::class))->hasMany('siblings', Post::class, 'discussion_id', 'discussion_id'),
            (new Extend\ApiResource(FirstCommentResource::class))
                ->fields(fn (): array => [ToMany::make('siblings')->type('posts')->includable()]),
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Endpoint\Show::class, fn (Endpoint\Show $endpoint) => $endpoint->eagerLoad('linked.replies.siblings'))
        );
        $this->field(ToOne::make('linked')->type('discussions'));
        $this->field(ToMany::make('replies')->collection(['groups', 'first-comments']));

        $this->app();
        Discussion::query()->where('id', 4)->update(['last_post_number' => 3]);
        Discussion::query()->where('id', 3)->update(['last_post_number' => 1]);

        $this->assertIncluded(
            ['discussions:3', 'discussions:1', 'first-comments:1', 'posts:1', 'posts:3'],
            'linked.linked.replies.siblings',
            '/api/discussions/4'
        );
    }

    /**
     * The users resource loads its groups in full, the discussions one doesn't.
     */
    #[Test]
    public function relations_through_another_model_are_scoped_by_the_field_of_their_owner()
    {
        $this->extend(
            (new Extend\Model(Discussion::class))->relationship('groups', fn (Discussion $discussion) => $discussion
                ->hasManyThrough(Group::class, Post::class, 'discussion_id', 'id', 'id', 'number')),
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Endpoint\Show::class, fn (Endpoint\Show $endpoint) => $endpoint->eagerLoad('subject.groups'))
        );
        $this->field(ToOne::make('subject')->collection(['users', 'discussions']));
        $this->field(ToMany::make('groups'));

        $this->app();
        Discussion::query()->where('id', 4)->update(['title' => Discussion::class, 'last_post_number' => 1]);
        Discussion::query()->where('id', 1)->update(['title' => User::class]);
        Post::query()->where('id', 1)->update(['number' => 10]);
        Post::query()->where('id', 3)->update(['number' => 11]);

        $this->assertIncluded(['discussions:1', 'groups:2', 'groups:10'], 'subject.groups', '/api/discussions/4');
    }

    /**
     * Relations of a batch of different models are loaded as those of the first.
     */
    #[Test]
    public function relations_beneath_a_mix_of_models_are_scoped()
    {
        $this->extend(
            (new Extend\Model(Group::class))->hasMany('replies', Post::class, 'discussion_id'),
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Endpoint\Index::class, fn (Endpoint\Index $endpoint) => $endpoint->eagerLoad('subject.replies'))
        );
        $this->field(ToOne::make('subject')->collection(['groups', 'discussions']));
        $this->field(ToMany::make('replies')->type('posts'));

        $this->app();
        Discussion::query()->whereIn('id', [1, 2])->update(['title' => Group::class, 'last_post_number' => 10, 'last_posted_at' => Carbon::now()->addDay()]);
        Discussion::query()->where('id', 4)->update(['title' => Discussion::class, 'last_post_number' => 1]);

        $this->assertIncluded(['groups:10', 'posts:1', 'posts:3'], 'subject,subject.replies');
    }

    /**
     * While a post is being created, PostResource::newModel() is a comment.
     */
    #[Test]
    #[DataProvider('collections')]
    public function the_scope_applies_while_creating_a_related_model(string|array $collection)
    {
        $this->field(ToOne::make('subject')->collection($collection));
        $this->registerCollections();

        $this->app();
        Discussion::query()->where('id', 1)->update(['last_post_number' => 2]);
        // Posting updates the column that stands in for the subject's ID.
        Discussion::saving(fn (Discussion $discussion): int => $discussion->last_post_number = 2);

        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 2,
                'json' => ['data' => [
                    'type' => 'posts',
                    'attributes' => ['content' => 'reply'],
                    'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
                ]],
            ])->withQueryParams(['include' => 'discussion,discussion.subject'])
        );
        $body = json_decode((string) $response->getBody(), true);

        $this->assertEquals(201, $response->getStatusCode(), json_encode($body));
        $this->assertSame(['discussions:1'], $this->identifiers($body['included']));
    }

    /**
     * @return array<string, array{string|string[]}>
     */
    public static function collections(): array
    {
        return ['resource types' => [['groups', 'posts']], 'named collection' => ['activity']];
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function loaders(): array
    {
        return ['loaded by the serializer' => [false], 'eager loaded' => [true]];
    }

    private function field(ToOne|ToMany $field, bool $eager = false): void
    {
        $extender = (new Extend\ApiResource(DiscussionResource::class))->fields(fn (): array => [$field->includable()]);

        if ($eager) {
            $extender->endpoint(Endpoint\Index::class, fn (Endpoint\Index $endpoint) => $endpoint->eagerLoad($field->name));
        }

        $this->extend($extender);
    }

    private function registerCollections(): void
    {
        $api = $this->app()->getContainer()->make(JsonApi::class);

        $api->collection(new RelatedCollection('activity', ['groups', 'posts']));
        $api->collection(new RelatedCollection('mixed', ['posts', 'discussions']));
        $api->collection(new RelatedCollection('by-class', [GroupResource::class, PostResource::class]));
    }

    private function assertIncluded(array $expected, string $include, string $uri = '/api/discussions'): void
    {
        $this->registerCollections();

        $response = $this->send($this->request('GET', $uri)->withQueryParams(['include' => $include]));
        $body = json_decode((string) $response->getBody(), true);

        $this->assertEquals(200, $response->getStatusCode(), json_encode($body));
        $this->assertEqualsCanonicalizing($expected, $this->identifiers($body['included'] ?? []));
    }

    private function identifiers(array $resources): array
    {
        return array_map(fn (array $resource): string => $resource['type'].':'.$resource['id'], $resources);
    }
}

class RelatedCollection implements Collection
{
    /**
     * @param string[] $resources
     */
    public function __construct(
        private readonly string $name,
        private readonly array $resources
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function resources(): array
    {
        return $this->resources;
    }

    public function resource(object $model, Context $context): ?string
    {
        foreach ($this->resources as $type) {
            if ($context->resource($type)->resource($model, $context)) {
                return $type;
            }
        }

        return null;
    }

    public function endpoints(): array
    {
        return [];
    }
}

/**
 * @extends AbstractDatabaseResource<CommentPost>
 */
class UnscopedCommentResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'unscoped-comments';
    }

    public function model(): string
    {
        return CommentPost::class;
    }
}

/**
 * @extends AbstractDatabaseResource<CommentPost>
 */
class FirstCommentResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'first-comments';
    }

    public function model(): string
    {
        return CommentPost::class;
    }

    public function scope(Builder $query, Context $context): void
    {
        $query->where('number', 1);
    }
}

/**
 * @extends AbstractDatabaseResource<Post>
 */
class CommentTypeResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'comment-type';
    }

    public function model(): string
    {
        return Post::class;
    }

    public function resource(object $model, Context $context): ?string
    {
        return $model->type === 'comment' ? $this->type() : null;
    }

    public function scope(Builder $query, Context $context): void
    {
        $query->where('number', 1);
    }
}
