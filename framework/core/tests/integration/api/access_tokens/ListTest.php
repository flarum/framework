<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\access_tokens;

use Carbon\Carbon;
use Flarum\Api\ApiKey;
use Flarum\Api\Client;
use Flarum\Group\Group;
use Flarum\Http\AccessToken;
use Flarum\Http\RequestUtil;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Support\Arr;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ListTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'normal3', 'email' => 'normal3@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'normal4', 'email' => 'normal4@machine.local', 'is_email_confirmed' => 1],
            ],
            AccessToken::class => [
                ['id' => 1, 'token' => 'a', 'user_id' => 1, 'last_activity_at' => Carbon::parse('2021-01-01 02:00:00'), 'type' => 'session'],
                ['id' => 2, 'token' => 'b', 'user_id' => 1, 'last_activity_at' => Carbon::parse('2021-01-01 02:00:00'), 'type' => 'session_remember'],
                ['id' => 3, 'token' => 'c', 'user_id' => 1, 'last_activity_at' => Carbon::parse('2021-01-01 02:00:00'), 'type' => 'developer'],
                ['id' => 4, 'token' => 'd', 'user_id' => 2, 'last_activity_at' => Carbon::parse('2021-01-01 02:00:00'), 'type' => 'developer'],
                ['id' => 5, 'token' => 'e', 'user_id' => 2, 'last_activity_at' => Carbon::parse('2021-01-01 02:00:00'), 'type' => 'developer'],
                ['id' => 6, 'token' => 'f', 'user_id' => 3, 'last_activity_at' => Carbon::parse('2021-01-01 02:00:00'), 'type' => 'developer'],
            ],
            Group::class => [
                ['id' => 100, 'name_singular' => 'test', 'name_plural' => 'test']
            ],
            'group_user' => [
                ['user_id' => 4, 'group_id' => 100]
            ],
            'group_permission' => [
                ['group_id' => 100, 'permission' => 'moderateAccessTokens']
            ],
            ApiKey::class => [
                ['key' => 'apikey', 'user_id' => 1, 'created_at' => Carbon::now()->toDateTimeString()],
            ],
        ]);
    }

    #[Test]
    #[DataProvider('tokenHeaderDataProvider')]
    public function user_can_list_tokens_with_a_token_header(string $token, int $currentId)
    {
        $this->prepareDatabase([
            AccessToken::class => [
                ['id' => 7, 'token' => 'g', 'user_id' => 1, 'last_activity_at' => Carbon::now(), 'type' => 'session_remember'],
            ],
        ]);

        $response = $this->send(
            $this->request('GET', '/api/access-tokens')
                ->withQueryParams(['filter' => ['user' => 1]])
                ->withAddedHeader('Authorization', "Token $token")
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $data = json_decode((string) $response->getBody(), true)['data'];

        $this->assertEqualsCanonicalizing([1, 2, 3, 7], Arr::pluck($data, 'id'));

        $currentIds = Arr::pluck(array_filter($data, fn (array $token) => $token['attributes']['isCurrent']), 'id');
        $this->assertEquals([$currentId], $currentIds);
    }

    public static function tokenHeaderDataProvider(): array
    {
        return [
            'remember token' => ['g', 7],
            'developer token' => ['c', 3],
        ];
    }

    #[Test]
    public function internal_api_calls_keep_the_parent_request_token()
    {
        /** @var Client $client */
        $client = $this->app()->getContainer()->make(Client::class);

        $parent = RequestUtil::withActor(new ServerRequest(), User::query()->findOrFail(1), AccessToken::query()->findOrFail(3));
        $response = $client->withParentRequest($parent)->get('/access-tokens');

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $data = json_decode((string) $response->getBody(), true)['data'];

        $currentIds = Arr::pluck(array_filter($data, fn (array $token) => $token['attributes']['isCurrent']), 'id');
        $this->assertEquals([3], $currentIds);
    }

    #[Test]
    public function internal_api_calls_for_another_actor_drop_the_parent_request_token()
    {
        /** @var Client $client */
        $client = $this->app()->getContainer()->make(Client::class);

        $parent = RequestUtil::withActor(new ServerRequest(), User::query()->findOrFail(2), AccessToken::query()->findOrFail(4));
        $response = $client->withParentRequest($parent)->withActor(User::query()->findOrFail(4))->get('/access-tokens');

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $data = json_decode((string) $response->getBody(), true)['data'];

        $this->assertContains('4', Arr::pluck($data, 'id'));
        $this->assertSame(array_fill(0, count($data), false), Arr::pluck($data, 'attributes.isCurrent'));
    }

    #[Test]
    public function no_token_is_current_with_an_api_key()
    {
        $response = $this->send(
            $this->request('GET', '/api/access-tokens')
                ->withAddedHeader('Authorization', 'Token apikey')
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $data = json_decode((string) $response->getBody(), true)['data'];

        $this->assertNotEmpty($data);
        $this->assertSame(array_fill(0, count($data), false), Arr::pluck($data, 'attributes.isCurrent'));
    }

    #[Test]
    #[DataProvider('deviceDataProvider')]
    public function device_describes_the_client_that_last_used_the_token(?string $userAgent, ?string $expected)
    {
        $this->prepareDatabase([
            AccessToken::class => [
                ['id' => 7, 'token' => 'g', 'user_id' => 1, 'last_activity_at' => Carbon::now(), 'last_user_agent' => $userAgent, 'type' => 'developer'],
            ],
        ]);

        $response = $this->send(
            $this->request('GET', '/api/access-tokens', ['authenticatedAs' => 1])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $data = json_decode((string) $response->getBody(), true)['data'];
        $attributes = Arr::pluck($data, 'attributes', 'id')[7];

        $this->assertArrayHasKey('device', $attributes);
        $this->assertSame($expected, $attributes['device']);
    }

    public static function deviceDataProvider(): array
    {
        return [
            'browser and system' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36', 'Chrome on Linux'],
            'browser only' => ['Mozilla/5.0 Firefox/120.0', 'Firefox'],
            'system only' => ['MyApp (Linux)', 'Linux'],
            'neither' => ['GuzzleHttp/7', 'GuzzleHttp/7'],
            'generic browser token' => ['Mozilla/5.0 (compatible; UptimeRobot/2.0)', 'Mozilla/5.0 (compatible; UptimeRobot/2.0)'],
            'generic browser token and system' => ['Mozilla/5.0 (Windows NT 10.0; en-US) WindowsPowerShell/5.1', 'Windows'],
            'empty' => ['', null],
            'blank' => [' ', null],
            'none' => [null, null],
        ];
    }

    #[Test]
    public function a_user_agent_that_is_not_valid_utf8_does_not_break_the_list()
    {
        $this->app();

        if ($this->database()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Only SQLite stores bytes that are not valid UTF-8.');
        }

        $this->database()->table('access_tokens')->where('id', 3)->update(['last_user_agent' => "Caf\xE9Client/1.0"]);

        $response = $this->send(
            $this->request('GET', '/api/access-tokens', ['authenticatedAs' => 1])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $data = json_decode((string) $response->getBody(), true)['data'];

        $this->assertSame('Caf?Client/1.0', Arr::pluck($data, 'attributes', 'id')[3]['device']);
    }

    #[Test]
    public function device_is_not_taken_from_the_viewer_when_the_token_has_no_user_agent()
    {
        $previous = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

        try {
            $response = $this->send(
                $this->request('GET', '/api/access-tokens', ['authenticatedAs' => 1])
            );
        } finally {
            if ($previous === null) {
                unset($_SERVER['HTTP_USER_AGENT']);
            } else {
                $_SERVER['HTTP_USER_AGENT'] = $previous;
            }
        }

        $data = json_decode((string) $response->getBody(), true)['data'];
        $attributes = Arr::pluck($data, 'attributes', 'id')[3];

        $this->assertArrayHasKey('device', $attributes);
        $this->assertNull($attributes['device']);
    }

    #[Test]
    #[DataProvider('canViewTokensDataProvider')]
    public function user_can_view_access_tokens(int $authenticatedAs, array $canViewIds)
    {
        $response = $this->send(
            $request = $this->request('GET', '/api/access-tokens', ['authenticatedAs' => $authenticatedAs])
        );

        $data = Arr::get(json_decode($contents = $response->getBody()->getContents(), true), 'data');

        $testsTokenId = AccessToken::findValid($request->getAttribute('tests_token'))->id;

        $this->assertEquals(200, $response->getStatusCode(), $contents);
        $this->assertEqualsCanonicalizing(array_merge($canViewIds, [$testsTokenId]), Arr::pluck($data, 'id'));

        $currentIds = Arr::pluck(array_filter($data, fn (array $token) => $token['attributes']['isCurrent']), 'id');
        $this->assertEquals([$testsTokenId], $currentIds);
    }

    #[Test]
    #[DataProvider('cannotSeeTokenValuesDataProvider')]
    public function user_cannot_see_token_values(int $authenticatedAs, ?int $userId, array $tokenValues)
    {
        if ($userId) {
            $filters = [
                'filter' => ['user' => $userId]
            ];
        }

        $response = $this->send(
            $this
                ->request('GET', '/api/access-tokens', ['authenticatedAs' => $authenticatedAs])
                ->withQueryParams($filters ?? [])
        );

        $data = Arr::get(json_decode($response->getBody()->getContents(), true), 'data');

        // There is always an additional null value to refer to the current session.
        if (! $userId || $authenticatedAs === $userId) {
            $tokenValues[] = null;
        }

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEqualsCanonicalizing($tokenValues, Arr::pluck($data, 'attributes.token'));
    }

    #[Test]
    #[DataProvider('needsPermissionToUseUserfilterDataProvider')]
    public function user_needs_permissions_to_use_user_filter(int $authenticatedAs, int $userId, array $canViewIds)
    {
        $response = $this->send(
            $request = $this->request('GET', '/api/access-tokens', ['authenticatedAs' => $authenticatedAs])
                ->withQueryParams([
                    'filter' => ['user' => $userId]
                ])
        );

        $data = Arr::get(json_decode($contents = $response->getBody()->getContents(), true), 'data');
        $testsTokenId = AccessToken::findValid($request->getAttribute('tests_token'))->id;

        if ($authenticatedAs === $userId) {
            $canViewIds[] = $testsTokenId;
        }

        $this->assertEquals(200, $response->getStatusCode(), $contents);
        $this->assertEqualsCanonicalizing($canViewIds, Arr::pluck($data, 'id'));
    }

    public static function canViewTokensDataProvider(): array
    {
        return [
            // Admin can view his and others access tokens.
            [1, [1, 2, 3, 4, 5, 6]],

            // User with moderateAccessTokens permission can view other users access tokens, except admins'.
            [4, [4, 5, 6]],

            // Normal users can only view their own.
            [2, [4, 5]],
            [3, [6]],
        ];
    }

    public static function cannotSeeTokenValuesDataProvider(): array
    {
        return [
            // Admin can only see his own developer token value.
            [1, null, [null, null, null, null, null, 'c']],
            [1, 1, [null, null, 'c']],
            [1, 2, [null, null]],
            [1, 3, [null]],

            // User with moderateAccessTokens permission can only see his own developer token value.
            [4, null, [null, null, null]],
            [4, 1, []],
            [4, 2, [null, null]],
            [4, 3, [null]],

            // Normal users can only see their own developer token.
            [2, null, ['d', 'e']],
            [3, null, ['f']],
        ];
    }

    public static function needsPermissionToUseUserfilterDataProvider(): array
    {
        return [
            // Admin can use user filter.
            [1, 1, [1, 2, 3]],
            [1, 2, [4, 5]],
            [1, 3, [6]],
            [1, 4, []],

            // User with moderateAccessTokens permission can use user filter, but not to see admins' tokens.
            [4, 1, []],
            [4, 2, [4, 5]],
            [4, 3, [6]],
            [4, 4, []],

            // Normal users cannot use the user filter
            [2, 1, []],
            [2, 2, [5, 4]],
            [3, 2, []],
            [3, 3, [6]],
        ];
    }
}
