<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\middleware;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Http\AccessToken;
use Flarum\Http\Middleware\AuthenticateWithSession;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class SessionTokenCheckerTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            AccessToken::class => [
                ['token' => 'first', 'user_id' => 1, 'last_activity_at' => Carbon::now(), 'type' => 'session_remember'],
                ['token' => 'second', 'user_id' => 1, 'last_activity_at' => Carbon::now(), 'type' => 'session_remember'],
                ['token' => 'third', 'user_id' => 1, 'last_activity_at' => Carbon::now(), 'type' => 'session_remember'],
            ],
        ]);
    }

    protected function remembered(string $path, string $token = 'first'): ResponseInterface
    {
        return $this->send(
            $this->request('GET', $path)->withCookieParams(['flarum_remember' => $token])
        );
    }

    protected function logIn(ResponseInterface $previous): ResponseInterface
    {
        return $this->send(
            $this->request('POST', '/login', [
                'cookiesFrom' => $previous,
                'json' => ['identification' => 'normal', 'password' => 'too-obscure'],
            ])->withHeader('X-CSRF-Token', $previous->getHeaderLine('X-CSRF-Token'))
        );
    }

    protected function startDiscussion(ResponseInterface $previous): ResponseInterface
    {
        return $this->send(
            $this->request('POST', '/api/discussions', [
                'cookiesFrom' => $previous,
                'json' => [
                    'data' => [
                        'type' => 'discussions',
                        'attributes' => ['title' => 'Session checks', 'content' => 'Who is still signed in?'],
                    ],
                ],
            ])->withHeader('X-CSRF-Token', $previous->getHeaderLine('X-CSRF-Token'))
        );
    }

    protected function assertPageClass(string $class, ResponseInterface $response): void
    {
        $this->assertMatchesRegularExpression('/<html[^>]* class="'.$class.'"/', (string) $response->getBody());
    }

    #[Test]
    public function a_session_continues_when_every_checker_accepts()
    {
        $this->extend(
            (new Extend\Auth)->addSessionTokenChecker('one', fn () => true),
            (new Extend\Auth)->addSessionTokenChecker('two', fn () => true)
        );

        $this->assertEquals(200, $this->remembered('/api/notifications')->getStatusCode());
        $this->assertNotNull(AccessToken::query()->where('token', 'first')->first());
    }

    #[Test]
    public function a_session_ends_when_a_later_checker_refuses()
    {
        $this->extend(
            (new Extend\Auth)->addSessionTokenChecker('one', fn () => true),
            (new Extend\Auth)->addSessionTokenChecker('two', fn () => false)
        );

        $this->assertEquals(401, $this->remembered('/api/notifications')->getStatusCode());
        $this->assertNull(AccessToken::query()->where('token', 'first')->first());
    }

    #[Test]
    public function checkers_after_a_refusal_do_not_run()
    {
        $laterCheckerRan = false;

        $this->extend(
            (new Extend\Auth)->addSessionTokenChecker('one', fn () => false),
            (new Extend\Auth)->addSessionTokenChecker('two', function () use (&$laterCheckerRan) {
                return $laterCheckerRan = true;
            })
        );

        $this->assertEquals(401, $this->remembered('/api/notifications')->getStatusCode());
        $this->assertFalse($laterCheckerRan);
    }

    #[Test]
    #[DataProvider('resultsOtherThanTrue')]
    public function any_result_other_than_true_refuses(mixed $result)
    {
        $this->extend((new Extend\Auth)->addSessionTokenChecker('one', fn () => $result));

        $this->assertEquals(401, $this->remembered('/api/notifications')->getStatusCode());
    }

    public static function resultsOtherThanTrue(): array
    {
        return ['null' => [null], 'integer' => [1], 'string' => ['true']];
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
        $checked = [];

        $this->extend(
            (new Extend\Auth)->addSessionTokenChecker('one', function (AccessToken $token, ServerRequestInterface $request) use (&$checked) {
                $checked[] = $token->token;

                return false;
            })
        );

        $this->app();
        $lastSeen = User::query()->find(1)->last_seen_at;

        $forum = $this->remembered('/', 'first');
        $admin = $this->remembered('/admin', 'second');
        $api = $this->remembered('/api/notifications', 'third');

        $this->assertEquals(['first', 'second', 'third'], $checked);
        $this->assertPageClass('guest-user', $forum);
        $this->assertEquals(403, $admin->getStatusCode());
        $this->assertEquals(401, $api->getStatusCode());
        $this->assertEquals(0, AccessToken::query()->whereIn('token', $checked)->count());
        $this->assertEquals($lastSeen, User::query()->find(1)->last_seen_at);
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
    public function a_refused_login_session_is_a_guest_on_the_forum()
    {
        $accepts = true;

        $this->extend(
            (new Extend\Auth)->addSessionTokenChecker('one', function () use (&$accepts) {
                return $accepts;
            })
        );

        $loggedIn = $this->logIn($this->send($this->request('GET', '/')));

        $this->assertPageClass('logged-in', $this->send($this->request('GET', '/', ['cookiesFrom' => $loggedIn])));
        $this->assertEquals(1, AccessToken::query()->where(['type' => 'session', 'user_id' => 2])->count());

        $accepts = false;

        $this->assertPageClass('guest-user', $this->send($this->request('GET', '/', ['cookiesFrom' => $loggedIn])));
        $this->assertEquals(0, AccessToken::query()->where(['type' => 'session', 'user_id' => 2])->count());
    }

    #[Test]
    public function the_session_from_a_refusing_response_can_log_in_again()
    {
        $this->extend((new Extend\Auth)->addSessionTokenChecker('one', RefusingSessionTokenChecker::class));

        $loggedIn = $this->logIn($this->send($this->request('GET', '/')));
        $refused = $this->send($this->request('GET', '/', ['cookiesFrom' => $loggedIn]));

        $this->assertPageClass('guest-user', $refused);
        $this->assertEquals(200, $this->logIn($refused)->getStatusCode());
    }

    #[Test]
    public function a_refused_post_gets_a_csrf_error()
    {
        $accepts = true;

        $this->extend(
            (new Extend\Auth)->addSessionTokenChecker('one', function () use (&$accepts) {
                return $accepts;
            })
        );

        $loggedIn = $this->logIn($this->send($this->request('GET', '/')));

        $this->assertEquals(201, $this->startDiscussion($loggedIn)->getStatusCode());

        $accepts = false;
        $refused = $this->startDiscussion($loggedIn);

        $this->assertEquals(400, $refused->getStatusCode());
        $this->assertEquals('csrf_token_mismatch', json_decode((string) $refused->getBody(), true)['errors'][0]['code']);

        $accepts = true;

        $this->assertEquals(401, $this->send($this->request('GET', '/api/notifications', ['cookiesFrom' => $loggedIn]))->getStatusCode());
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
