<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Api\Endpoint\Index;
use Flarum\Api\Endpoint\Show;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Relation and ability names given to an endpoint are names even when a global
 * function shares them: file() and rename() are PHP's, event() is Flarum's.
 */
class EndpointNamesMatchingFunctionsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Someone else\'s', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Hello</p></t>'],
            ],
        ]);
    }

    #[Test]
    #[DataProvider('relationsMatchingFunctions')]
    public function it_eager_loads_a_relation_named_like_a_function(string $relation, string|array $relations)
    {
        $this->assertEagerLoads($relation, fn (Index $endpoint) => $endpoint->eagerLoad($relations));
    }

    public static function relationsMatchingFunctions(): array
    {
        return [
            'a string' => ['file', 'file'],
            'in an array' => ['file', ['file', 'user']],
            'in another case' => ['fileOwner', 'fileOwner'],
            'a Flarum helper' => ['event', 'event'],
        ];
    }

    /**
     * An included relation that isn't loaded yet makes the endpoint look for
     * the eager loads beneath it, which goes through all of them again.
     */
    #[Test]
    public function it_eager_loads_a_relation_named_like_a_function_alongside_an_include()
    {
        $this->assertEagerLoads('file', fn (Index $endpoint) => $endpoint->eagerLoad('file'), ['include' => 'firstPost']);
    }

    #[Test]
    public function it_eager_loads_a_relation_named_like_a_function_returned_by_a_closure()
    {
        $this->assertEagerLoads('file', fn (Index $endpoint) => $endpoint->eagerLoad(fn (): array => ['file']), ['include' => 'firstPost']);
    }

    #[Test]
    #[DataProvider('actorsAndStatuses')]
    public function it_checks_an_ability_named_like_a_function(int $actorId, int $status)
    {
        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Show::class, fn (Show $endpoint) => $endpoint->can('rename'))
        );

        $response = $this->send($this->request('GET', '/api/discussions/1', ['authenticatedAs' => $actorId]));

        $this->assertEquals($status, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    #[DataProvider('actorsAndStatuses')]
    public function it_checks_an_ability_named_like_a_function_returned_by_a_closure(int $actorId, int $status)
    {
        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Show::class, fn (Show $endpoint) => $endpoint->can(fn (Discussion $discussion): string => 'rename'))
        );

        $response = $this->send($this->request('GET', '/api/discussions/1', ['authenticatedAs' => $actorId]));

        $this->assertEquals($status, $response->getStatusCode(), (string) $response->getBody());
    }

    public static function actorsAndStatuses(): array
    {
        return [
            'an admin may rename it' => [1, 200],
            'another member may not' => [2, 403],
        ];
    }

    private function assertEagerLoads(string $relation, callable $eagerLoad, array $query = []): void
    {
        $discussions = null;

        $this->extend(
            (new Extend\Model(Discussion::class))
                ->hasOne($relation, Post::class, 'discussion_id'),
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Index::class, function (Index $endpoint) use ($eagerLoad, &$discussions) {
                    return $eagerLoad($endpoint)->after(function ($context, $data) use (&$discussions) {
                        return $discussions = $data;
                    });
                })
        );

        $response = $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => 1])->withQueryParams($query)
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertCount(1, $discussions);
        $this->assertTrue($discussions[0]->relationLoaded($relation));
    }
}
