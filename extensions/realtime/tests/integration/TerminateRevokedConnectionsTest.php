<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\integration;

use Carbon\Carbon;
use Flarum\Api\ApiKey;
use Flarum\Extend;
use Flarum\Http\AccessToken;
use Flarum\Realtime\Push\Jobs\TerminateConnectionsJob;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Pusher\ApiErrorException;
use Pusher\Pusher;

class TerminateRevokedConnectionsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /**
     * Each termination: the route's subject (users, tokens or api_keys), which
     * one, and how many access tokens user 2 still had.
     *
     * @var array<int, array{0: string, 1: string, 2: int}>
     */
    private array $terminated = [];

    /** @var string[] request bodies sent to the websocket server */
    private array $bodies = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-realtime');

        $this->extend(
            (new Extend\Csrf)
                ->exemptRoute('globalLogout')
                ->exemptRoute('logout')
                ->exemptRoute('savePassword')
        );

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(), // id 2
            ],
            AccessToken::class => [
                ['id' => 10, 'token' => 'other-session', 'user_id' => 2, 'last_activity_at' => Carbon::now(), 'type' => 'session_remember'],
            ],
            ApiKey::class => [
                ['id' => 30, 'key' => 'integration', 'user_id' => 2, 'created_at' => Carbon::now()],
            ],
            'password_tokens' => [
                ['token' => 'reset-token', 'user_id' => 2, 'created_at' => Carbon::now()],
            ],
        ]);
    }

    private function fakePusher(): void
    {
        $terminated = &$this->terminated;
        $bodies = &$this->bodies;

        $this->bindPusher(new class($terminated, $bodies) extends Pusher {
            /**
             * @param array<int, array{0: string, 1: string, 2: int}> $terminated
             * @param string[] $bodies
             */
            public function __construct(private array &$terminated, private array &$bodies)
            {
                parent::__construct('key', 'secret', 'app');
            }

            public function post(string $path, $body, array $params = [])
            {
                $this->bodies[] = $body;
                [, $subject, $id] = explode('/', $path);
                $this->terminated[] = [$subject, $id, AccessToken::query()->where('user_id', 2)->count()];

                return (object) [];
            }
        });
    }

    private function bindPusher(Pusher $pusher): void
    {
        $this->app()->getContainer()->instance(Pusher::class, $pusher);
        $this->app()->getContainer()->instance(TerminateConnectionsJob::INLINE_CLIENT, $pusher);
    }

    #[Test]
    public function logging_out_everywhere_terminates_the_users_sockets(): void
    {
        $this->app();
        $this->fakePusher();

        $response = $this->send($this->request('POST', '/global-logout', ['authenticatedAs' => 2]));

        $this->assertSame(204, $response->getStatusCode());
        // The last termination must come after every token is gone, or a socket
        // reconnecting at once would be authorized again.
        $this->assertSame(['users', '2', 0], end($this->terminated));
        // The server ignores a repeated signed request, so they must differ.
        $this->assertSame($this->bodies, array_unique($this->bodies));
    }

    #[Test]
    public function logging_out_terminates_that_sessions_sockets(): void
    {
        $this->app();
        $this->fakePusher();

        $response = $this->send($this->request('POST', '/logout', ['authenticatedAs' => 2]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertCount(1, $this->terminated);
        $this->assertSame('tokens', $this->terminated[0][0]);
        $this->assertNotSame('10', $this->terminated[0][1]);
        $this->assertSame(1, $this->terminated[0][2]);
    }

    #[Test]
    public function revoking_another_session_terminates_its_sockets(): void
    {
        $this->app();
        $this->fakePusher();

        $response = $this->send($this->request('DELETE', '/api/access-tokens/10', ['authenticatedAs' => 2]));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame([['tokens', '10', 1]], $this->terminated);
    }

    #[Test]
    public function terminating_all_other_sessions_terminates_the_users_sockets(): void
    {
        $this->app();
        $this->fakePusher();

        $response = $this->send($this->request('DELETE', '/api/sessions', ['authenticatedAs' => 2]));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame([['users', '2', 1]], $this->terminated);
    }

    #[Test]
    public function suspending_the_user_terminates_their_sockets_once_their_sessions_are_gone(): void
    {
        $this->extension('flarum-suspend');
        $this->app();
        $this->fakePusher();

        $user = User::findOrFail(2);
        $user->suspended_until = Carbon::now()->addDay();
        $user->save();

        $this->assertSame([['users', '2', 0]], $this->terminated);
    }

    #[Test]
    public function changing_the_password_terminates_the_users_sockets(): void
    {
        $this->app();
        $this->fakePusher();

        $response = $this->send($this->request('POST', '/reset', [
            'json' => ['passwordToken' => 'reset-token', 'password' => 'new-password', 'password_confirmation' => 'new-password'],
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([['users', '2', 0]], $this->terminated);
    }

    #[Test]
    public function deleting_the_user_terminates_their_sockets(): void
    {
        $this->app();
        $this->fakePusher();

        $response = $this->send($this->request('DELETE', '/api/users/2', ['authenticatedAs' => 1]));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame([['users', '2']], array_map(fn (array $t): array => [$t[0], $t[1]], $this->terminated));
    }

    #[Test]
    public function deleting_the_user_without_its_event_terminates_their_sockets(): void
    {
        $this->app();
        $this->fakePusher();

        // As GDPR erasure does: the model is deleted, and its Deleted event never dispatched.
        User::query()->findOrFail(2)->delete();

        $this->assertSame([['users', '2']], array_map(fn (array $t): array => [$t[0], $t[1]], $this->terminated));
    }

    #[Test]
    public function deleting_an_api_key_terminates_its_sockets(): void
    {
        $this->app();
        $this->fakePusher();

        ApiKey::query()->findOrFail(30)->delete();

        $this->assertSame([['api_keys', '30']], array_map(fn (array $t): array => [$t[0], $t[1]], $this->terminated));
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_failed_attempt_does_not_break_logging_out(\Throwable $failure): void
    {
        $this->app();
        $this->bindPusher(new class($failure) extends Pusher {
            public function __construct(private \Throwable $failure)
            {
                parent::__construct('key', 'secret', 'app');
            }

            public function post(string $path, $body, array $params = [])
            {
                throw $this->failure;
            }
        });

        $response = $this->send($this->request('POST', '/global-logout', ['authenticatedAs' => 2]));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame(0, AccessToken::query()->where('user_id', 2)->count());
    }

    public static function failures(): array
    {
        return [
            'unreachable' => [new ApiErrorException('Connection refused')],
            // A reset mid-response, as on a websocket server restart.
            'reset' => [new RequestException('cURL error 56: Recv failure', new Request('POST', 'http://127.0.0.1/'))],
        ];
    }
}
