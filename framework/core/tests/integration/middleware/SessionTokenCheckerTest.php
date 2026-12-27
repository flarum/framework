<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\middleware;

use Carbon\Carbon;
use Flarum\Api\Client;
use Flarum\Extend;
use Flarum\Http\AccessToken;
use Flarum\Http\Middleware\AuthenticateWithSession;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Guest;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class SessionTokenCheckerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2021-01-01 02:30:00');

        $this->prepareDatabase([
            AccessToken::class => [
                ['token' => 'first', 'user_id' => 1, 'last_activity_at' => '2021-01-01 02:00:00', 'type' => 'session_remember'],
                ['token' => 'second', 'user_id' => 1, 'last_activity_at' => '2021-01-01 02:00:00', 'type' => 'session_remember'],
                ['token' => 'third', 'user_id' => 1, 'last_activity_at' => '2021-01-01 02:00:00', 'type' => 'session_remember'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function remembered(string $path, string $token = 'first'): ResponseInterface
    {
        return $this->send(
            $this->request('GET', $path)->withCookieParams(['flarum_remember' => $token])
        );
    }

    protected function post(string $path, ResponseInterface $previous, array $json = []): ResponseInterface
    {
        return $this->send(
            $this->request('POST', $path, ['cookiesFrom' => $previous, 'json' => $json])
                ->withHeader('X-CSRF-Token', $previous->getHeaderLine('X-CSRF-Token'))
        );
    }

    #[Test]
    public function a_remembered_session_refused_on_a_later_request_is_a_guest()
    {
        $accepts = true;

        $this->extend((new Extend\Auth)->addSessionTokenChecker('one', function () use (&$accepts) {
            return $accepts;
        }));

        $this->assertEquals(200, $this->remembered('/api/notifications')->getStatusCode());

        $lastSeen = User::query()->find(1)->last_seen_at;
        $accepts = false;
        Carbon::setTestNow('2021-01-01 03:30:00');

        $this->assertEquals(401, $this->remembered('/api/notifications')->getStatusCode());
        $this->assertNull(AccessToken::query()->where('token', 'first')->first());
        $this->assertEquals($lastSeen, User::query()->find(1)->last_seen_at);

        $accepts = true;

        $this->assertEquals(401, $this->remembered('/api/notifications')->getStatusCode());
    }

    #[Test]
    public function a_token_is_touched_only_after_it_is_accepted()
    {
        $checkedActivity = null;

        $this->extend((new Extend\Auth)->addSessionTokenChecker('one', function (AccessToken $token) use (&$checkedActivity) {
            $checkedActivity = $token->last_activity_at->toDateTimeString();

            return true;
        }));

        $this->remembered('/api/notifications');

        $this->assertEquals('2021-01-01 02:00:00', $checkedActivity);
        $this->assertEquals('2021-01-01 02:30:00', AccessToken::query()->where('token', 'first')->first()->last_activity_at->toDateTimeString());
    }

    #[Test]
    #[DataProvider('resultsOtherThanTrue')]
    public function the_first_result_other_than_true_refuses(mixed $result)
    {
        $laterCheckerRan = false;

        $this->extend(
            (new Extend\Auth)->addSessionTokenChecker('one', fn () => true),
            (new Extend\Auth)->addSessionTokenChecker('two', fn () => $result),
            (new Extend\Auth)->addSessionTokenChecker('three', function () use (&$laterCheckerRan) {
                return $laterCheckerRan = true;
            })
        );

        $this->assertEquals(401, $this->remembered('/api/notifications')->getStatusCode());
        $this->assertFalse($laterCheckerRan);
    }

    public static function resultsOtherThanTrue(): array
    {
        return ['null' => [null], 'truthy' => [1]];
    }

    #[Test]
    public function a_checker_can_be_removed()
    {
        $this->extend(
            (new Extend\Auth)->addSessionTokenChecker('one', RefusingSessionTokenChecker::class),
            (new Extend\Auth)->removeSessionTokenChecker('one')
        );

        $this->assertEquals(200, $this->remembered('/api/notifications')->getStatusCode());
    }

    #[Test]
    public function one_registration_covers_forum_admin_and_api()
    {
        $this->extend((new Extend\Auth)->addSessionTokenChecker('one', RefusingSessionTokenChecker::class));

        $this->assertEquals(200, $this->remembered('/', 'first')->getStatusCode());
        $this->assertEquals(403, $this->remembered('/admin', 'second')->getStatusCode());
        $this->assertEquals(401, $this->remembered('/api/notifications', 'third')->getStatusCode());
        $this->assertEquals(0, AccessToken::query()->count());
    }

    #[Test]
    public function a_refused_post_gets_a_csrf_error()
    {
        $accepts = true;

        $this->extend((new Extend\Auth)->addSessionTokenChecker('one', function () use (&$accepts) {
            return $accepts;
        }));

        $signedIn = $this->remembered('/api/notifications');

        $this->assertEquals(204, $this->post('/api/notifications/read', $signedIn)->getStatusCode());

        $accepts = false;
        $refused = $this->post('/api/notifications/read', $signedIn);

        $this->assertEquals(400, $refused->getStatusCode());
        $this->assertEquals('csrf_token_mismatch', json_decode((string) $refused->getBody(), true)['errors'][0]['code']);
    }

    #[Test]
    public function a_refused_session_can_log_in_again()
    {
        $this->extend((new Extend\Auth)->addSessionTokenChecker('one', RefusingSessionTokenChecker::class));

        $loggedIn = $this->post('/login', $this->remembered('/'), ['identification' => 'admin', 'password' => 'password']);

        $this->assertEquals(200, $loggedIn->getStatusCode());
    }

    #[Test]
    public function a_replacement_of_the_middleware_can_refuse_a_token()
    {
        $this->extend((new Extend\Middleware('api'))->replace(AuthenticateWithSession::class, RefusingAuthenticateWithSession::class));

        $this->assertEquals(401, $this->remembered('/api/notifications')->getStatusCode());
    }

    #[Test]
    public function a_replacement_with_its_own_constructor_runs_the_checkers()
    {
        $this->extend(
            (new Extend\Middleware('api'))->replace(AuthenticateWithSession::class, ConstructedAuthenticateWithSession::class),
            (new Extend\Auth)->addSessionTokenChecker('one', RefusingSessionTokenChecker::class)
        );

        $this->assertEquals(401, $this->remembered('/api/notifications')->getStatusCode());
    }

    #[Test]
    public function the_internal_api_client_skips_a_replacement_of_the_middleware()
    {
        $this->extend((new Extend\Middleware('api'))->replace(AuthenticateWithSession::class, RefusingAuthenticateWithSession::class));

        $response = $this->app()->getContainer()->make(Client::class)
            ->withActor(new Guest())
            ->get('/discussions');

        $this->assertEquals(200, $response->getStatusCode());
    }
}

class RefusingSessionTokenChecker
{
    public function __invoke(AccessToken $token, ServerRequestInterface $request): bool
    {
        return false;
    }
}

class ConstructedAuthenticateWithSession extends AuthenticateWithSession
{
    public function __construct(
        protected SettingsRepositoryInterface $settings
    ) {
    }
}

class RefusingAuthenticateWithSession extends AuthenticateWithSession
{
    protected function acceptsToken(AccessToken $token, ServerRequestInterface $request): bool
    {
        return false;
    }
}
