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
use Flarum\Api\Client;
use Flarum\Api\Context;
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

class PrecognitionTest extends TestCase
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
                ['id' => 2, 'title' => 'Private', 'user_id' => 1, 'is_private' => 1, 'created_at' => Carbon::now()],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Hello</p></t>', 'number' => 1, 'created_at' => Carbon::now()],
            ],
            Notification::class => [
                ['id' => 1, 'user_id' => 2, 'from_user_id' => 1, 'type' => 'discussionRenamed', 'subject_id' => 1, 'created_at' => Carbon::now()],
            ],
        ]);
    }

    #[Test]
    public function valid_dry_runs_of_core_endpoints_write_nothing_and_dispatch_no_events()
    {
        // Authenticating as a user creates an access token, so this comes before the snapshot.
        $requests = [
            $this->jsonRequest('POST', '/api/users', null, ['data' => ['attributes' => ['username' => 'newcomer', 'email' => 'newcomer@machine.local', 'password' => 'long-enough-password']]]),
            $this->jsonRequest('PATCH', '/api/users/2', 1, ['data' => ['attributes' => ['email' => 'changed@machine.local', 'isEmailConfirmed' => false], 'relationships' => ['groups' => ['data' => [['type' => 'groups', 'id' => '4']]]]]]),
            $this->jsonRequest('POST', '/api/groups', 1, ['data' => ['attributes' => ['nameSingular' => 'precog', 'namePlural' => 'precogs']]]),
            $this->jsonRequest('PATCH', '/api/groups/4', 1, ['data' => ['attributes' => ['nameSingular' => 'precog', 'namePlural' => 'precogs', 'isHidden' => true]]]),
            $this->jsonRequest('POST', '/api/discussions', 2, ['data' => ['attributes' => ['title' => 'A new discussion', 'content' => 'Some content']]]),
            $this->jsonRequest('PATCH', '/api/discussions/1', 2, ['data' => ['attributes' => ['title' => 'Renamed']]]),
            $this->jsonRequest('POST', '/api/posts', 2, ['data' => ['attributes' => ['content' => 'A reply'], 'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]]]]),
            $this->jsonRequest('PATCH', '/api/posts/1', 2, ['data' => ['attributes' => ['content' => 'Edited']]]),
            $this->jsonRequest('PATCH', '/api/notifications/1', 2, ['data' => ['attributes' => ['isRead' => true]]]),
            $this->jsonRequest('POST', '/api/access-tokens', 1, ['data' => ['attributes' => ['title' => 'Precog']]]),
        ];

        // Authenticating updates last_seen_at when it is older than three minutes.
        User::query()->update(['last_seen_at' => Carbon::now()]);

        $before = $this->snapshot();

        $events = [];
        $this->app()->getContainer()->make(Dispatcher::class)->listen('Flarum\\*\\Event\\*', function (string $name) use (&$events): void {
            $events[] = $name;
        });

        foreach ($requests as $request) {
            $response = $this->send($this->precognitive($request));

            $this->assertEquals(204, $response->getStatusCode(), $request->getMethod().' '.$request->getUri()->getPath().': '.$response->getBody());
            $this->assertEquals('true', $response->getHeaderLine('Precognition-Success'));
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

    #[Test]
    public function a_request_without_the_header_is_unaffected()
    {
        $response = $this->send($this->jsonRequest('PATCH', '/api/discussions/1', 2, ['data' => ['attributes' => ['title' => 'Renamed']]]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertFalse($response->hasHeader('Precognition'));
        $this->assertEquals('Renamed', Discussion::query()->find(1)->title);
    }

    #[Test]
    public function a_call_through_the_api_client_ignores_the_browsers_header()
    {
        $_SERVER['HTTP_PRECOGNITION'] = 'true';

        $this->app()->getContainer()->make(Client::class)
            ->withActor(User::query()->find(1))
            ->withBody(['data' => ['attributes' => ['nameSingular' => 'precog', 'namePlural' => 'precogs']]])
            ->post('/groups');

        $this->assertTrue(Group::query()->where('name_singular', 'precog')->exists());
    }

    /**
     * The refused bodies are invalid as well, so the refusal has to come before validation.
     */
    public static function failingRequests(): array
    {
        $tooLong = str_repeat('x', 300);

        return [
            'hidden model' => [404, 'PATCH', '/api/discussions/2', 2, ['title' => $tooLong]],
            'guest' => [401, 'POST', '/api/access-tokens', null, ['title' => $tooLong]],
            'missing permission' => [403, 'POST', '/api/groups', 2, ['nameSingular' => $tooLong]],
            'sign-up closed' => [403, 'POST', '/api/users', null, ['username' => 'bad name!']],
            'field not writable' => [403, 'PATCH', '/api/users/1', 2, ['username' => 'bad name!']],
            'invalid input' => [422, 'POST', '/api/groups', 1, ['nameSingular' => $tooLong, 'namePlural' => '']],
        ];
    }

    #[Test]
    #[DataProvider('failingRequests')]
    public function a_dry_run_fails_like_the_real_request(int $status, string $method, string $path, ?int $as, array $attributes)
    {
        // Debug mode adds stack traces to the bodies.
        $this->config('debug', false);
        $this->setting('allow_sign_up', false);

        $body = ['data' => ['attributes' => $attributes]];

        $real = $this->send($this->jsonRequest($method, $path, $as, $body));
        $dryRun = $this->send($this->precognitive($this->jsonRequest($method, $path, $as, $body)));

        $this->assertEquals($status, $real->getStatusCode(), (string) $real->getBody());
        $this->assertEquals($status, $dryRun->getStatusCode(), (string) $dryRun->getBody());
        $this->assertEquals((string) $real->getBody(), (string) $dryRun->getBody());

        $this->assertEquals('true', $dryRun->getHeaderLine('Precognition'));
        $this->assertStringContainsString('Precognition', $dryRun->getHeaderLine('Vary'));
    }

    public static function validateOnly(): array
    {
        return [
            'listed' => ['nameSingular', ['nameSingular']],
            'listed with nested rules' => ['aliases', ['aliases.0']],
            'not listed' => ['unknownField, namePlural', []],
            'empty list' => [' ', ['nameSingular', 'aliases.0']],
            'only unknown names' => ['unknownField, other', ['nameSingular', 'aliases.0']],
        ];
    }

    #[Test]
    #[DataProvider('validateOnly')]
    public function validate_only_limits_validation_to_the_listed_fields(string $only, array $invalidFields)
    {
        $this->extend(
            (new Extend\ApiResource(GroupResource::class))
                ->fields(fn (): array => [AliasesField::make('aliases')->writable()])
        );

        $response = $this->send($this->precognitive($this->jsonRequest('POST', '/api/groups', 1, [
            'data' => ['attributes' => ['namePlural' => 'precogs', 'aliases' => ['too long']]],
        ]))->withHeader('Precognition-Validate-Only', $only));

        $errors = json_decode((string) $response->getBody(), true)['errors'] ?? [];

        $this->assertEquals($invalidFields !== [] ? 422 : 204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(array_map(fn (string $field): string => "/data/attributes/$field", $invalidFields), Arr::pluck($errors, 'source.pointer'));
    }

    #[Test]
    public function validate_only_does_not_skip_field_authorization()
    {
        $response = $this->send($this->precognitive($this->jsonRequest('PATCH', '/api/users/2', 2, [
            'data' => ['attributes' => ['isEmailConfirmed' => true, 'preferences' => ['followAfterReply' => true]]],
        ]))->withHeader('Precognition-Validate-Only', 'preferences'));

        $this->assertEquals(403, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_real_request_ignores_validate_only()
    {
        $response = $this->send($this->jsonRequest('POST', '/api/groups', 1, [
            'data' => ['attributes' => ['namePlural' => 'precogs']],
        ])->withHeader('Precognition-Validate-Only', 'namePlural'));

        $errors = json_decode((string) $response->getBody(), true)['errors'] ?? [];

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(['/data/attributes/nameSingular'], Arr::pluck($errors, 'source.pointer'));
        $this->assertFalse(Group::query()->where('name_plural', 'precogs')->exists());
    }

    #[Test]
    public function dry_runs_skip_the_throttlers_for_writes()
    {
        $this->extend((new Extend\ThrottleApi)->set('blockEverything', fn (): bool => true));

        $request = fn (): ServerRequestInterface => $this->jsonRequest('PATCH', '/api/discussions/1', 1, ['data' => ['attributes' => ['title' => 'Renamed']]]);

        $this->assertEquals(429, $this->send($request())->getStatusCode());
        $this->assertEquals(204, $this->send($this->precognitive($request()))->getStatusCode());
    }
}

class AliasesField extends Schema\Arr
{
    public function getValidationRules(Context $context): array
    {
        return parent::getValidationRules($context) + ["$this->name.*" => ['max:5']];
    }
}
