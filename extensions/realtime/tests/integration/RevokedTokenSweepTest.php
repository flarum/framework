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
use Flarum\Http\AccessToken;
use Flarum\Realtime\Websocket\Channel\Manager;
use Flarum\Realtime\Websocket\RevokedTokenSweep;
use Flarum\Realtime\Websocket\Settings;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use Ratchet\ConnectionInterface;
use stdClass;

class RevokedTokenSweepTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-realtime');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(), // id 2
            ],
            AccessToken::class => [
                ['id' => 20, 'token' => 'valid', 'user_id' => 2, 'last_activity_at' => Carbon::now(), 'type' => 'session'],
                ['id' => 21, 'token' => 'expired', 'user_id' => 2, 'last_activity_at' => Carbon::now()->subYears(10), 'type' => 'session'],
            ],
            ApiKey::class => [
                ['id' => 30, 'key' => 'kept', 'user_id' => 2, 'created_at' => Carbon::now()],
                ['id' => 31, 'key' => 'erased', 'user_id' => 2, 'created_at' => Carbon::now()],
            ],
        ]);
    }

    #[Test]
    public function sockets_whose_token_expired_or_was_deleted_are_dropped(): void
    {
        $manager = $this->app()->getContainer()->make(Manager::class);

        $valid = $this->subscribe($manager, '1.1', 20);
        $expired = $this->subscribe($manager, '1.2', 21);
        $deleted = $this->subscribe($manager, '1.3', 22);

        $this->app()->getContainer()->make(RevokedTokenSweep::class)();

        $this->assertNull($valid->closedWith);
        $this->assertSame(4200, $expired->closedWith);
        $this->assertSame(4200, $deleted->closedWith);
        $this->assertSame(['token:20'], $manager->credentialsInUse());
    }

    #[Test]
    public function sockets_whose_api_key_was_deleted_without_events_are_dropped(): void
    {
        $manager = $this->app()->getContainer()->make(Manager::class);

        $kept = $this->subscribe($manager, '1.1', apiKey: 30);
        $erased = $this->subscribe($manager, '1.2', apiKey: 31);
        // As GDPR erasure does: a bulk delete, without model events.
        ApiKey::query()->where('id', 31)->delete();

        $this->app()->getContainer()->make(RevokedTokenSweep::class)();

        $this->assertNull($kept->closedWith);
        $this->assertSame(4200, $erased->closedWith);
        $this->assertSame(['apiKey:30'], $manager->credentialsInUse());
    }

    #[Test]
    public function a_token_revoked_before_any_socket_used_it_is_caught_by_the_quick_check(): void
    {
        $manager = $this->app()->getContainer()->make(Manager::class);
        $sweep = $this->app()->getContainer()->make(RevokedTokenSweep::class);

        $sweep->checkNew();
        $socket = $this->subscribe($manager, '1.1', 21);
        $sweep->checkNew();

        $this->assertSame(4200, $socket->closedWith);
    }

    #[Test]
    public function a_token_wrongly_found_revoked_is_accepted_again_once_rechecked(): void
    {
        $manager = $this->app()->getContainer()->make(Manager::class);
        $sweep = $this->app()->getContainer()->make(RevokedTokenSweep::class);

        // As if the daemon's clock had run ahead of the forum's.
        $manager->terminateCredentialConnections(['token:20']);

        $declined = $this->subscribe($manager, '1.1', 20);
        $this->assertSame([], $manager->credentialsInUse());
        $this->assertNull($declined->closedWith);

        $sweep->checkNew();

        $this->assertSame(4200, $declined->closedWith, 'Told to reconnect, and subscribe again.');
        $this->subscribe($manager, '1.2', 20);
        $this->assertSame(['token:20'], $manager->credentialsInUse());
    }

    #[Test]
    public function new_tokens_are_checked_again_after_a_failed_check(): void
    {
        $manager = $this->app()->getContainer()->make(Manager::class);
        $this->subscribe($manager, '1.1', 21);

        $failing = new class($manager) extends RevokedTokenSweep {
            protected function check(array $tokens): void
            {
                throw new \RuntimeException('Database unavailable');
            }
        };

        // The failure must reach the timer, which logs it.
        $this->expectExceptionMessage('Database unavailable');

        try {
            $failing->checkNew();
        } finally {
            $this->assertSame(['token:21'], $manager->takeNewCredentials());
        }
    }

    private function subscribe(Manager $manager, string $socketId, ?int $token = null, ?int $apiKey = null): ConnectionInterface
    {
        $connection = new class implements ConnectionInterface {
            public ?string $socketId = null;
            public ?int $closedWith = null;

            public function send($data): void
            {
            }

            public function close($code = 1000): void
            {
                $this->closedWith = $code;
            }
        };
        $connection->socketId = $socketId;
        $manager->connectionOpened($connection);

        $secret = $this->app()->getContainer()->make(Settings::class)->appSecret;
        $payload = new stdClass();
        $payload->channel_data = json_encode(['user' => 2, ...($apiKey ? ['apiKey' => $apiKey] : ['token' => $token])]);
        $payload->auth = 'key:'.hash_hmac('sha256', "$socketId:private-user=2:$payload->channel_data", $secret);

        $manager->subscribeToChannel($connection, 'private-user=2', $payload);

        return $connection;
    }
}
