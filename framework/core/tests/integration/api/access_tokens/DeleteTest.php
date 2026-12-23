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
use Flarum\Group\Group;
use Flarum\Http\AccessToken;
use Flarum\Http\DeveloperAccessToken;
use Flarum\Http\RememberAccessToken;
use Flarum\Http\SessionAccessToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Event\OtherSessionsTerminated;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class DeleteTest extends TestCase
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
                ['id' => 5, 'token' => 'e', 'user_id' => 2, 'last_activity_at' => Carbon::parse('2021-01-01 02:00:00'), 'type' => 'session'],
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
            ]
        ]);
    }

    #[Test]
    #[DataProvider('canDeleteTokensDataProvider')]
    public function user_can_delete_tokens(int $authenticatedAs, array $canDeleteIds)
    {
        foreach ($canDeleteIds as $id) {
            $response = $this->send(
                $this->request('DELETE', "/api/access-tokens/$id", ['authenticatedAs' => $authenticatedAs])
            );

            $this->assertEquals(204, $response->getStatusCode());
        }
    }

    #[Test]
    #[DataProvider('cannotDeleteTokensDataProvider')]
    public function user_cannot_delete_tokens(int $authenticatedAs, array $canDeleteIds)
    {
        foreach ($canDeleteIds as $id) {
            $response = $this->send(
                $this->request('DELETE', "/api/access-tokens/$id", ['authenticatedAs' => $authenticatedAs])
            );

            $this->assertEquals(404, $response->getStatusCode());
        }
    }

    #[Test]
    #[DataProvider('canModerateDataProvider')]
    public function moderating_a_users_tokens_and_revoking_one_agree(int $actorId, int $userId, bool $canModerate, bool $canRevoke)
    {
        $this->app();

        $actor = User::query()->findOrFail($actorId);
        $user = User::query()->findOrFail($userId);

        $this->assertSame($canModerate, $actor->can('moderateAccessTokens', $user));
        $this->assertSame($canRevoke, $actor->can('revoke', $user->accessTokens()->firstOrFail()));

        $response = $this->send(
            $this->request('GET', "/api/users/$userId", ['authenticatedAs' => $actorId])
        );

        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame($canModerate, $body['data']['attributes']['canModerateAccessTokens']);
    }

    public static function canModerateDataProvider(): array
    {
        return [
            'admin, own' => [1, 1, true, true],
            'admin, member' => [1, 2, true, true],
            'moderator, member' => [4, 2, true, true],
            'moderator, admin' => [4, 1, false, false],
            'member, own' => [2, 2, false, true],
            'member, other member' => [2, 3, false, false],
            'member, admin' => [2, 1, false, false],
        ];
    }

    #[Test]
    public function user_cannot_delete_current_session_token()
    {
        $responseWithSession = $this->send(
            $this->requestWithCsrfToken(
                $this->request('POST', '/login', [
                    'json' => [
                        'identification' => 'admin',
                        'password' => 'password',
                    ]
                ])
            )
        );

        $sessionToken = AccessToken::query()
            ->where('user_id', 1)
            ->where('type', SessionAccessToken::$type)
            ->latest('id')
            ->first();

        $csrfToken = $responseWithSession->getHeaderLine('X-CSRF-Token');

        $request = $this->requestWithCookiesFrom(
            $this->request('DELETE', "/api/access-tokens/$sessionToken->id")->withHeader('X-CSRF-Token', $csrfToken),
            $responseWithSession
        );

        $response = $this->send($request);

        $this->assertEquals(403, $response->getStatusCode(), $response->getBody()->getContents());
    }

    #[Test]
    public function user_can_terminate_all_other_sessions()
    {
        $responseWithSession = $this->send(
            $this->requestWithCsrfToken(
                $this->request('POST', '/login', [
                    'json' => [
                        'identification' => 'admin',
                        'password' => 'password',
                    ]
                ])
            )
        );

        $sessionToken = AccessToken::query()
            ->where('user_id', 1)
            ->where('type', SessionAccessToken::$type)
            ->latest()
            ->first();

        $csrfToken = $responseWithSession->getHeaderLine('X-CSRF-Token');

        $request = $this->requestWithCookiesFrom(
            $this->request('DELETE', '/api/sessions')->withHeader('X-CSRF-Token', $csrfToken),
            $responseWithSession
        );

        $response = $this->send($request);

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals(
            1, // It doesn't delete current session
            AccessToken::query()
                ->where('user_id', 1)
                ->where(function ($query) {
                    $query
                        ->where('type', SessionAccessToken::$type)
                        ->orWhere('type', RememberAccessToken::$type);
                })
                ->count()
        );
    }

    #[Test]
    public function terminating_all_other_sessions_with_a_token_header_keeps_that_token()
    {
        $this->prepareDatabase([
            AccessToken::class => [
                ['id' => 7, 'token' => 'g', 'user_id' => 1, 'last_activity_at' => Carbon::now(), 'type' => 'session_remember'],
            ],
        ]);

        $response = $this->send(
            $this->request('DELETE', '/api/sessions')->withAddedHeader('Authorization', 'Token g')
        );

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(
            ['g'],
            AccessToken::query()
                ->where('user_id', 1)
                ->whereIn('type', [SessionAccessToken::$type, RememberAccessToken::$type])
                ->pluck('token')
                ->all()
        );

        $response = $this->send(
            $this->request('GET', '/api/access-tokens')->withAddedHeader('Authorization', 'Token g')
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function terminating_all_other_sessions_with_an_api_key_ends_every_session()
    {
        $this->prepareDatabase([
            ApiKey::class => [
                ['key' => 'apikey', 'user_id' => 1, 'created_at' => Carbon::now()->toDateTimeString()],
            ],
        ]);

        $response = $this->send(
            $this->request('DELETE', '/api/sessions')->withAddedHeader('Authorization', 'Token apikey')
        );

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(
            0,
            AccessToken::query()
                ->where('user_id', 1)
                ->whereIn('type', [SessionAccessToken::$type, RememberAccessToken::$type])
                ->count()
        );
    }

    #[Test]
    public function user_can_delete_the_token_a_token_header_authenticated_with()
    {
        $this->prepareDatabase([
            AccessToken::class => [
                ['id' => 7, 'token' => 'g', 'user_id' => 1, 'last_activity_at' => Carbon::now(), 'type' => 'session_remember'],
            ],
        ]);

        $response = $this->send(
            $this->request('DELETE', '/api/access-tokens/7')->withAddedHeader('Authorization', 'Token g')
        );

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(AccessToken::query()->find(7));
    }

    #[Test]
    public function terminting_all_other_sessions_does_not_delete_dev_tokens()
    {
        $response = $this->send(
            $this->request('DELETE', '/api/sessions', [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals(
            1,
            AccessToken::query()
                ->where('user_id', 1)
                ->where('type', DeveloperAccessToken::$type)
                ->count()
        );
    }

    #[Test]
    public function terminating_all_other_sessions_dispatches_an_event_after_the_tokens_are_gone()
    {
        $dispatched = [];

        $this->app()->getContainer()->make(Dispatcher::class)->listen(
            OtherSessionsTerminated::class,
            function (OtherSessionsTerminated $event) use (&$dispatched) {
                $dispatched[] = [
                    $event->user->id,
                    AccessToken::query()->where('user_id', 1)->where('type', SessionAccessToken::$type)->count(),
                ];
            }
        );

        $response = $this->send(
            $this->request('DELETE', '/api/sessions', [
                'authenticatedAs' => 1,
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertSame([[1, 0]], $dispatched);
    }

    #[Test]
    public function terminating_no_other_sessions_dispatches_no_event()
    {
        $this->app();

        AccessToken::query()->where('user_id', 2)->whereIn('type', [SessionAccessToken::$type, RememberAccessToken::$type])->delete();

        $dispatched = false;

        $this->app()->getContainer()->make(Dispatcher::class)->listen(
            OtherSessionsTerminated::class,
            function () use (&$dispatched) {
                $dispatched = true;
            }
        );

        $response = $this->send(
            $this->request('DELETE', '/api/sessions', [
                'authenticatedAs' => 2,
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertFalse($dispatched);
    }

    public static function canDeleteTokensDataProvider(): array
    {
        return [
            // Admin can delete any user tokens.
            [1, [1, 2, 3, 4, 5, 6]],

            // User with moderateAccessTokens permission can delete any tokens, except admins'.
            [4, [4, 5, 6]],

            // Normal users can only delete their own.
            [2, [4, 5]],
            [3, [6]],
        ];
    }

    public static function cannotDeleteTokensDataProvider(): array
    {
        return [
            // Normal users cannot delete other users' tokens.
            [2, [1, 2]],
            [3, [1, 4]],

            // User with moderateAccessTokens permission cannot delete admins' tokens.
            [4, [1, 2, 3]],
        ];
    }
}
