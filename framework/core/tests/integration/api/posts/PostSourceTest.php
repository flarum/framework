<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\posts;

use Carbon\Carbon;
use Flarum\Api\ApiKey;
use Flarum\Api\Client;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Http\AccessToken;
use Flarum\Http\RequestUtil;
use Flarum\Post\Post;
use Flarum\Post\PostSource;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;

class PostSourceTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'mod', 'email' => 'mod@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['group_id' => Group::MODERATOR_ID, 'user_id' => 3],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => __CLASS__, 'created_at' => Carbon::now()->subDay(), 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 3, 'last_post_number' => 4],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'created_at' => Carbon::now()->subDay(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t>web</t>'],
                ['id' => 2, 'discussion_id' => 1, 'number' => 2, 'created_at' => Carbon::now()->subHours(2), 'user_id' => 2, 'type' => 'comment', 'content' => '<t>api</t>', 'created_via' => 'api'],
                ['id' => 3, 'discussion_id' => 1, 'number' => 3, 'created_at' => Carbon::now()->subHour(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t>mcp</t>', 'created_via' => 'mcp', 'created_via_name' => 'claude.ai'],
                ['id' => 4, 'discussion_id' => 1, 'number' => 4, 'created_at' => Carbon::now()->subMinutes(30), 'user_id' => 2, 'type' => 'discussionRenamed', 'content' => '["a","b"]'],
            ],
            ApiKey::class => [
                ['key' => 'mastertoken', 'user_id' => null, 'created_at' => Carbon::now()],
            ],
            AccessToken::class => [
                ['token' => 'developertoken', 'user_id' => 2, 'type' => 'developer', 'created_at' => Carbon::now(), 'last_activity_at' => Carbon::now()],
            ],
            'group_permission' => [
                ['permission' => 'viewPostSource', 'group_id' => Group::MODERATOR_ID],
            ],
        ]);
    }

    #[Test]
    public function reply_from_the_forum_has_no_source()
    {
        $post = $this->reply($this->request('POST', '/api/posts', ['authenticatedAs' => 2, 'json' => $this->replyBody()]));

        $this->assertNull($post->created_via);
        $this->assertNull($post->created_via_name);
    }

    #[Test]
    public function reply_with_an_api_key_records_api()
    {
        $post = $this->reply(
            $this->request('POST', '/api/posts', ['json' => $this->replyBody()])
                ->withAddedHeader('Authorization', 'Token mastertoken; userId=2')
        );

        $this->assertEquals('api', $post->created_via);
        $this->assertNull($post->created_via_name);
    }

    #[Test]
    public function reply_with_a_developer_token_records_api()
    {
        $post = $this->reply(
            $this->request('POST', '/api/posts', ['json' => $this->replyBody()])
                ->withAddedHeader('Authorization', 'Token developertoken')
        );

        $this->assertEquals('api', $post->created_via);
    }

    #[Test]
    public function first_post_of_a_discussion_records_the_source()
    {
        $response = $this->send(
            $this->request('POST', '/api/discussions', [
                'json' => ['data' => ['type' => 'discussions', 'attributes' => ['title' => 'Via the API', 'content' => 'First post made with a token']]],
            ])->withAddedHeader('Authorization', 'Token developertoken')
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $id = json_decode((string) $response->getBody(), true)['data']['id'];

        $this->assertEquals('api', Discussion::query()->findOrFail($id)->firstPost->created_via);
    }

    #[Test]
    public function source_cannot_be_set_by_the_client()
    {
        $body = $this->replyBody();
        $body['data']['attributes']['source'] = 'mcp';
        $body['data']['attributes']['sourceName'] = 'Claude';

        $response = $this->send($this->request('POST', '/api/posts', ['authenticatedAs' => 2, 'json' => $body]));

        // Read-only fields are refused rather than ignored.
        $this->assertEquals(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(4, Post::query()->count());
    }

    public static function actorsAllowed(): array
    {
        return [
            'admin' => [1],
            'group with the permission' => [3],
        ];
    }

    public static function actorsNotAllowed(): array
    {
        return [
            'guest' => [null],
            'member' => [2],
        ];
    }

    #[Test]
    #[DataProvider('actorsAllowed')]
    public function source_is_shown_to_those_allowed(int $actorId)
    {
        $attributes = $this->attributes('/api/posts/3', $actorId);

        $this->assertSame('mcp', $attributes['source']);
        $this->assertSame('claude.ai', $attributes['sourceName']);

        $attributes = $this->attributes('/api/posts/1', $actorId);

        $this->assertArrayHasKey('source', $attributes);
        $this->assertNull($attributes['source']);

        $this->assertTrue($this->attributes('/api', $actorId)['showPostSource']);
    }

    #[Test]
    #[DataProvider('actorsNotAllowed')]
    public function source_is_hidden_from_everyone_else(?int $actorId)
    {
        $attributes = $this->attributes('/api/posts/3', $actorId);

        $this->assertArrayNotHasKey('source', $attributes);
        $this->assertArrayNotHasKey('sourceName', $attributes);

        $this->assertFalse($this->attributes('/api', $actorId)['showPostSource']);
    }

    #[Test]
    public function guests_see_sources_when_everyone_is_allowed()
    {
        $this->database()->table('group_permission')->insert(['permission' => 'viewPostSource', 'group_id' => Group::GUEST_ID]);

        $this->assertSame('mcp', $this->attributes('/api/posts/3', null)['source']);
        $this->assertSame('mcp', $this->attributes('/api/posts/3', 2)['source']);
        $this->assertTrue($this->attributes('/api', null)['showPostSource']);
        $this->assertEquals(['3'], $this->listIds(['source' => 'mcp'], null));
    }

    #[Test]
    public function filters_by_source()
    {
        $this->assertEquals(['3'], $this->listIds(['source' => 'mcp']));
        $this->assertEquals(['2', '3'], $this->listIds(['source' => 'api,mcp']));
        $this->assertEquals(['3'], $this->listIds(['source' => 'MCP']), 'Matching ignores case on every database.');

        Post::query()->whereKey(2)->update(['created_via' => '0']);
        $this->assertEquals(['2'], $this->listIds(['source' => '0']), 'A key of "0" is a key, not an empty value.');
    }

    #[Test]
    public function negating_several_sources_keeps_only_forum_posts()
    {
        $this->assertEquals(['1'], $this->listIds(['-source' => 'api,mcp']));
    }

    #[Test]
    public function source_cannot_be_changed_on_update()
    {
        $response = $this->send($this->request('PATCH', '/api/posts/1', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'posts', 'id' => '1', 'attributes' => ['source' => 'mcp']]],
        ]));

        $this->assertEquals(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(Post::query()->findOrFail(1)->created_via);
    }

    #[Test]
    public function event_posts_have_no_source_fields()
    {
        $response = $this->send($this->request('GET', '/api/posts/4', ['authenticatedAs' => 1]));
        $attributes = json_decode((string) $response->getBody(), true)['data']['attributes'];

        $this->assertArrayNotHasKey('source', $attributes);
    }

    #[Test]
    public function internal_api_calls_keep_the_parent_request_source()
    {
        /** @var Client $client */
        $client = $this->app()->getContainer()->make(Client::class);

        $parent = RequestUtil::withPostSource(
            RequestUtil::withActor(new ServerRequest(), User::query()->findOrFail(2)),
            new PostSource('email', 'Email')
        );
        $response = $client->withParentRequest($parent)->withBody($this->replyBody())->post('/posts');

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $post = Post::query()->findOrFail(json_decode((string) $response->getBody(), true)['data']['id']);
        $this->assertEquals('email', $post->created_via);
        $this->assertEquals('Email', $post->created_via_name);
    }

    #[Test]
    public function negated_filter_keeps_posts_made_in_the_forum()
    {
        $this->assertEquals(['1', '2'], $this->listIds(['-source' => 'mcp']));
    }

    #[Test]
    #[DataProvider('actorsNotAllowed')]
    public function filter_is_ignored_for_those_not_allowed(?int $actorId)
    {
        $this->assertEquals(['1', '2', '3'], $this->listIds(['source' => 'mcp'], $actorId));
        $this->assertEquals(['1', '2', '3'], $this->listIds(['-source' => 'mcp'], $actorId));
    }

    protected function replyBody(): array
    {
        return [
            'data' => [
                'type' => 'posts',
                'attributes' => ['content' => 'A reply long enough to pass validation'],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
            ],
        ];
    }

    protected function reply(ServerRequestInterface $request): Post
    {
        $response = $this->send($request);

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        return Post::query()->findOrFail(json_decode((string) $response->getBody(), true)['data']['id']);
    }

    protected function attributes(string $path, ?int $actorId): array
    {
        $response = $this->send($this->request('GET', $path, $actorId ? ['authenticatedAs' => $actorId] : []));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    /**
     * @return list<string>
     */
    protected function listIds(array $filter, ?int $actorId = 3): array
    {
        $response = $this->send(
            $this->request('GET', '/api/posts', $actorId ? ['authenticatedAs' => $actorId] : [])
                ->withQueryParams(['filter' => [...$filter, 'type' => 'comment'], 'sort' => 'createdAt'])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $ids = array_column(json_decode((string) $response->getBody(), true)['data'], 'id');
        sort($ids);

        return array_values($ids);
    }
}
