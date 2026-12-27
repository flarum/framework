<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\precognition;

require_once __DIR__.'/PrecognitionTestHelpers.php';

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Endpoint\Create;
use Flarum\Api\Endpoint\Update;
use Flarum\Api\Resource\GroupResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;

class SideEffectsTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use PrecognitionTestHelpers;

    protected const TABLES = [
        'users', 'groups', 'group_user', 'discussions', 'posts', 'access_tokens',
        'email_tokens', 'password_tokens', 'notifications', 'discussion_user',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Public', 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 1, 'created_at' => Carbon::now()],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Hello</p></t>', 'number' => 1, 'created_at' => Carbon::now()],
            ],
            Notification::class => [
                ['id' => 1, 'user_id' => 2, 'from_user_id' => 1, 'type' => 'discussionRenamed', 'subject_id' => 1, 'read_at' => null, 'created_at' => Carbon::now()],
            ],
        ]);
    }

    #[Test]
    public function valid_precognitive_writes_change_nothing()
    {
        $requests = [
            ['POST', '/api/users', null, ['data' => ['type' => 'users', 'attributes' => ['username' => 'newcomer', 'email' => 'newcomer@machine.local', 'password' => 'long-enough-password']]]],
            ['PATCH', '/api/users/2', 2, ['data' => ['type' => 'users', 'id' => '2', 'attributes' => ['preferences' => ['discloseOnline' => false]]]]],
            ['PATCH', '/api/users/2', 1, ['data' => ['type' => 'users', 'id' => '2', 'attributes' => ['email' => 'changed@machine.local', 'isEmailConfirmed' => false], 'relationships' => ['groups' => ['data' => [['type' => 'groups', 'id' => '4']]]]]]],
            ['POST', '/api/groups', 1, ['data' => ['type' => 'groups', 'attributes' => ['nameSingular' => 'precog', 'namePlural' => 'precogs']]]],
            ['PATCH', '/api/groups/4', 1, ['data' => ['type' => 'groups', 'id' => '4', 'attributes' => ['nameSingular' => 'Mod', 'namePlural' => 'Mods', 'isHidden' => true]]]],
            ['POST', '/api/discussions', 2, ['data' => ['type' => 'discussions', 'attributes' => ['title' => 'A new discussion', 'content' => 'Some content']]]],
            ['PATCH', '/api/discussions/1', 2, ['data' => ['type' => 'discussions', 'id' => '1', 'attributes' => ['title' => 'Renamed']]]],
            ['POST', '/api/posts', 2, ['data' => ['type' => 'posts', 'attributes' => ['content' => 'A reply'], 'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]]]]],
            ['PATCH', '/api/posts/1', 2, ['data' => ['type' => 'posts', 'id' => '1', 'attributes' => ['content' => 'Edited']]]],
            ['PATCH', '/api/posts/1', 1, ['data' => ['type' => 'posts', 'id' => '1', 'attributes' => ['isHidden' => true]]]],
            ['PATCH', '/api/notifications/1', 2, ['data' => ['type' => 'notifications', 'id' => '1', 'attributes' => ['isRead' => true]]]],
            ['POST', '/api/access-tokens', 1, ['data' => ['type' => 'access-tokens', 'attributes' => ['title' => 'Precog']]]],
        ];

        // Build every request first: authenticating as a user creates an access token.
        $requests = array_map(fn (array $request): ServerRequestInterface => $this->precognitive($this->jsonRequest($request[0], $request[1], $request[3], $request[2])), $requests);

        // Authenticating updates last_seen_at when it is older than three minutes.
        User::query()->update(['last_seen_at' => Carbon::now()]);

        $before = $this->snapshot();

        $events = [];
        $this->app()->getContainer()->make(Dispatcher::class)->listen('*', function (string $name) use (&$events) {
            if (str_starts_with($name, 'Flarum\\') && str_contains($name, '\\Event\\')) {
                $events[] = $name;
            }
        });

        foreach ($requests as $request) {
            $response = $this->send($request);

            $this->assertEquals(204, $response->getStatusCode(), $request->getMethod().' '.$request->getUri()->getPath().': '.$response->getBody());
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertSame([], $events);
    }

    /**
     * @return array<string, array<string, mixed>[]>
     */
    protected function snapshot(): array
    {
        $snapshot = [];

        foreach (static::TABLES as $table) {
            $snapshot[$table] = $this->database()->table($table)->get()
                // Authenticating updates these columns of the access token.
                ->map(fn (object $row): array => Arr::except((array) $row, ['last_activity_at', 'last_ip_address', 'last_user_agent']))
                ->sort()
                ->values()
                ->all();
        }

        return $snapshot;
    }

    public static function groupWrites(): array
    {
        return [
            'create' => ['create', 'POST', '/api/groups'],
            'update' => ['update', 'PATCH', '/api/groups/4'],
        ];
    }

    #[Test]
    #[DataProvider('groupWrites')]
    public function setters_and_after_hooks_do_not_run(string $endpoint, string $method, string $path)
    {
        $ran = [];

        $setter = function () use (&$ran): void {
            $ran[] = 'setter';
        };

        $after = function (Context $context, Group $group) use (&$ran): Group {
            $ran[] = 'after';

            return $group;
        };

        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->field('nameSingular', fn (Schema\Str $field): Schema\Str => $field->set($setter))
                ->endpoint($endpoint, fn (Create|Update $endpoint): Create|Update => $endpoint->after($after))
        );

        $this->assertValidGroupDryRun($method, $path);
        $this->assertSame([], $ran);
    }

    #[Test]
    #[DataProvider('groupWrites')]
    public function a_replaced_action_does_not_run(string $endpoint, string $method, string $path)
    {
        $ran = false;

        $action = function () use (&$ran): Group {
            $ran = true;

            return Group::findOrFail(4);
        };

        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->endpoint($endpoint, fn (Create|Update $endpoint): Create|Update => $endpoint->action($action))
        );

        $this->assertValidGroupDryRun($method, $path);
        $this->assertFalse($ran);
    }

    protected function assertValidGroupDryRun(string $method, string $path): void
    {
        $response = $this->send($this->precognitive($this->jsonRequest($method, $path, ['data' => ['type' => 'groups', 'attributes' => [
            'nameSingular' => 'precog', 'namePlural' => 'precogs',
        ]]], 1)));

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
    }
}
