<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Websocket;

use Flarum\Foundation\Config;
use Flarum\Realtime\Websocket\Channel\Manager;
use Flarum\Realtime\Websocket\Connection\SeenSignatures;
use Flarum\Realtime\Websocket\Connection\TerminateConnections;
use Flarum\Realtime\Websocket\Connection\TriggerEvent;
use Flarum\Realtime\Websocket\Exception\InvalidSignature;
use Flarum\Realtime\Websocket\Settings;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Pusher\Pusher;
use Ratchet\ConnectionInterface;
use stdClass;

final class TerminateConnectionsTest extends TestCase
{
    private const string APP_ID = '1';
    private const string APP_KEY = 'test-app-key';
    private const string APP_SECRET = 'test-app-secret';

    private Manager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $container = new Container();

        $settings = $this->createStub(Settings::class);
        $settings->method('__get')->willReturnCallback(fn (string $name) => match ($name) {
            'appKey' => self::APP_KEY,
            'appSecret' => self::APP_SECRET,
            'maxConnections' => 1000,
            'maxChannelsPerConnection' => 100,
            'maxClientEventsPerSecond' => 10,
            default => null,
        });

        $config = $this->createStub(Config::class);
        $config->method('url')->willReturn(new Uri('https://flarum.local'));

        $this->manager = new Manager($settings, $config);

        $container->instance(Settings::class, $settings);
        $container->instance(Manager::class, $this->manager);
        $container->singleton(SeenSignatures::class);
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    #[Test]
    public function every_socket_of_the_user_is_closed_and_leaves_its_channels(): void
    {
        $tabA = $this->subscribedAs('1.1', 2, ['private-typing=5']);
        $tabB = $this->subscribedAs('1.2', 2);
        $other = $this->subscribedAs('1.3', 3, ['private-typing=5']);

        $this->manager->terminateUserConnections(2);

        $this->assertSame(4200, $tabA->closedWith, 'A reconnecting close code lets a session that is still valid authorize again.');
        $this->assertSame(4200, $tabB->closedWith);
        $this->assertNull($other->closedWith);

        $this->assertNull($this->manager->find('private-user=2'));
        $this->assertSame(['1.3'], $this->manager->find('private-typing=5')->socketIds());
        $this->assertNull($this->manager->userIdForConnection($tabA));
        $this->assertSame(3, $this->manager->userIdForConnection($other));
    }

    #[Test]
    public function a_user_with_no_open_sockets_is_a_no_op(): void
    {
        $other = $this->subscribedAs('1.3', 3);

        $this->manager->terminateUserConnections(2);

        $this->assertNull($other->closedWith);
    }

    #[Test]
    public function a_socket_opened_before_a_termination_cannot_join_the_users_channel_afterwards(): void
    {
        // A stolen session can get a signature for a spare socket it hasn't
        // subscribed yet; it must not verify once the session is revoked.
        $spare = $this->opened('1.9');
        $this->manager->terminateUserConnections(2);

        $this->assertFalse($this->subscribe($spare, 'private-user=2'));
        $this->assertSame(4200, $spare->closedWith);
        $this->assertNull($this->manager->find('private-user=2'));
    }

    #[Test]
    public function a_socket_opened_after_a_termination_joins_as_usual(): void
    {
        $this->manager->terminateUserConnections(2);
        $fresh = $this->opened('1.9');

        $this->assertTrue($this->subscribe($fresh, 'private-user=2'));
        $this->assertNull($fresh->closedWith);
    }

    #[Test]
    public function a_termination_only_restricts_that_users_channel(): void
    {
        $other = $this->opened('1.9');
        $this->manager->terminateUserConnections(2);

        $this->assertTrue($this->subscribe($other, 'private-user=3'));
    }

    #[Test]
    public function a_cutoff_is_kept_while_an_older_socket_is_open(): void
    {
        $spare = $this->opened('1.9');
        $this->manager->terminateUserConnections(2);
        $this->opened('1.10');

        $this->manager->pruneTerminations();

        $this->assertFalse($this->subscribe($spare, 'private-user=2'));
    }

    #[Test]
    public function a_cutoff_older_than_every_open_socket_is_forgotten(): void
    {
        $this->manager->terminateUserConnections(2);
        $this->opened('1.10');

        $this->manager->pruneTerminations();

        // Only a socket without an opening time (none in production) could
        // still be refused; it is let through once the cutoff is gone.
        $this->assertTrue($this->subscribe($this->connection('1.11'), 'private-user=2'));
    }

    #[Test]
    public function the_signed_endpoint_terminates_the_user_named_in_its_path(): void
    {
        $victim = $this->subscribedAs('1.1', 7);
        $other = $this->subscribedAs('1.2', 5);

        $response = $this->callTerminate(7);

        $this->assertStringStartsWith('HTTP/1.1 200', $response);
        $this->assertSame(4200, $victim->closedWith);
        $this->assertNull($other->closedWith);
    }

    #[Test]
    public function a_user_id_added_to_the_query_does_not_redirect_a_signed_request(): void
    {
        // The router merges route parameters into the query, where a query
        // parameter of the same name wins. The path is signed; the extra query
        // parameter is not.
        $victim = $this->subscribedAs('1.1', 7);
        $other = $this->subscribedAs('1.2', 5);

        $this->callTerminate(7, ['userId' => '5']);

        $this->assertSame(4200, $victim->closedWith);
        $this->assertNull($other->closedWith);
    }

    #[Test]
    public function a_signed_request_outside_the_timestamp_window_terminates_nothing(): void
    {
        $victim = $this->subscribedAs('1.1', 7);

        $response = $this->callTerminate(7, timestamp: time() - SeenSignatures::WINDOW - 1);

        $this->assertStringStartsWith('HTTP/1.1 400', $response);
        $this->assertNull($victim->closedWith);
    }

    #[Test]
    public function a_replayed_request_terminates_nothing(): void
    {
        $timestamp = time();
        $this->subscribedAs('1.1', 7);
        $this->callTerminate(7, timestamp: $timestamp);

        $reconnected = $this->opened('1.2');
        $this->assertTrue($this->subscribe($reconnected, 'private-user=7'));
        $response = $this->callTerminate(7, timestamp: $timestamp);

        $this->assertStringStartsWith('HTTP/1.1 200', $response);
        $this->assertNull($reconnected->closedWith);
    }

    #[Test]
    public function sockets_bound_to_a_token_are_terminated_with_it(): void
    {
        $revoked = $this->subscribedAs('1.1', 2, token: 10);
        $sameUserOtherSession = $this->subscribedAs('1.2', 2, token: 11);
        $unbound = $this->subscribedAs('1.3', 3);

        $this->assertEqualsCanonicalizing(['token:10', 'token:11'], $this->manager->credentialsInUse());

        $this->manager->terminateCredentialConnections(['token:10']);

        $this->assertSame(4200, $revoked->closedWith);
        $this->assertNull($sameUserOtherSession->closedWith);
        $this->assertNull($unbound->closedWith);
        $this->assertSame(['token:11'], $this->manager->credentialsInUse());
    }

    #[Test]
    public function a_signature_bound_to_a_revoked_token_is_refused(): void
    {
        $this->subscribedAs('1.1', 2, token: 10);
        $spare = $this->opened('1.2');

        $this->manager->terminateCredentialConnections(['token:10']);

        $this->assertFalse($this->subscribe($spare, 'private-user=2', $this->binding(2, 10)));
        // Declined, not closed: a reconnect would bring the same token back.
        $this->assertNull($spare->closedWith);
        $this->assertNull($this->manager->find('private-user=2'));
        $this->assertSame([], $this->manager->credentialsInUse());
        $this->assertTrue($this->subscribe($this->opened('1.3'), 'private-user=2', $this->binding(2, 11)));
    }

    #[Test]
    public function an_invalid_signature_reveals_nothing_about_revocations(): void
    {
        $spare = $this->opened('1.2');
        $this->manager->terminateUserConnections(2);

        $payload = new stdClass();
        $payload->auth = self::APP_KEY.':not-a-signature';

        try {
            $this->manager->subscribeToChannel($spare, 'private-user=2', $payload);
            $this->fail('An invalid signature must be refused.');
        } catch (InvalidSignature) {
        }

        $this->assertNull($spare->closedWith);
    }

    #[Test]
    public function unsubscribing_from_another_users_channel_keeps_the_sockets_own_binding(): void
    {
        $this->subscribedAs('1.5', 5, token: 50);
        $socket = $this->subscribedAs('1.2', 2, token: 20);

        $this->manager->unsubscribeFromChannel($socket, 'private-user=5', new stdClass());

        $this->assertSame(2, $this->manager->userIdForConnection($socket));
        $this->assertEqualsCanonicalizing(['token:20', 'token:50'], $this->manager->credentialsInUse());
    }

    #[Test]
    public function newly_bound_tokens_are_handed_out_once(): void
    {
        $this->subscribedAs('1.1', 2, token: 10);
        $this->subscribedAs('1.2', 3, token: 11);

        $this->assertEqualsCanonicalizing(['token:10', 'token:11'], $this->manager->takeNewCredentials());
        $this->assertSame([], $this->manager->takeNewCredentials());
    }

    #[Test]
    public function a_token_the_socket_already_holds_is_not_checked_again_for_each_channel(): void
    {
        $socket = $this->subscribedAs('1.1', 2, token: 10);
        $this->manager->takeNewCredentials();

        $this->subscribe($socket, 'private-typing=5', $this->binding(2, 10));

        $this->assertSame([], $this->manager->takeNewCredentials());
    }

    #[Test]
    public function the_signed_token_endpoint_terminates_only_that_tokens_sockets(): void
    {
        $revoked = $this->subscribedAs('1.1', 2, ['private-typing=5'], token: 10);
        $otherSession = $this->subscribedAs('1.2', 2, token: 11);

        $response = $this->signedRequest(TerminateConnections::class, '/apps/'.self::APP_ID.'/tokens/10/terminate_connections', '{}', time(), ['tokenId' => '10']);

        $this->assertStringStartsWith('HTTP/1.1 200', $response);
        $this->assertSame(4200, $revoked->closedWith);
        $this->assertNull($otherSession->closedWith);
        $this->assertFalse($this->subscribe($this->opened('1.3'), 'private-user=2', $this->binding(2, 10)), 'A signature held for the revoked token is refused.');
    }

    #[Test]
    public function the_signed_api_key_endpoint_terminates_only_that_keys_sockets(): void
    {
        $revoked = $this->opened('1.1');
        $this->subscribe($revoked, 'private-user=2', $this->apiKeyBinding(2, 10));
        $sameIdAsAToken = $this->subscribedAs('1.2', 2, token: 10);

        $this->assertEqualsCanonicalizing(['apiKey:10', 'token:10'], $this->manager->credentialsInUse());

        $response = $this->signedRequest(TerminateConnections::class, '/apps/'.self::APP_ID.'/api_keys/10/terminate_connections', '{}', time(), ['apiKeyId' => '10']);

        $this->assertStringStartsWith('HTTP/1.1 200', $response);
        $this->assertSame(4200, $revoked->closedWith);
        $this->assertNull($sameIdAsAToken->closedWith);
        $this->assertFalse($this->subscribe($this->opened('1.3'), 'private-typing=5', $this->apiKeyBinding(2, 10)), 'A signature held for the deleted key is refused.');
    }

    #[Test]
    public function a_presence_member_is_terminated_with_its_api_key(): void
    {
        $member = $this->opened('1.1');
        $this->assertTrue($this->subscribe($member, 'presence-online', json_encode(['user_id' => '2', 'user_info' => [], 'apiKey' => 4])));

        $this->manager->terminateCredentialConnections(['apiKey:4']);

        $this->assertSame(4200, $member->closedWith);
    }

    #[Test]
    public function a_malformed_signature_is_refused_without_revealing_the_server(): void
    {
        set_error_handler(fn (int $errno, string $errstr, string $file): never => throw new \Exception("$errstr, $file"), E_WARNING);

        try {
            $victim = $this->subscribedAs('1.1', 7);
            $response = $this->signedRequest(TerminateConnections::class, '/apps/'.self::APP_ID.'/users/7/terminate_connections', '{}', time(), ['userId' => '7', 'auth_signature' => ['x']]);
        } finally {
            restore_error_handler();
        }

        $this->assertStringStartsWith('HTTP/1.1 400', $response);
        $this->assertStringNotContainsString('.php', $response);
        $this->assertNull($victim->closedWith);
    }

    #[Test]
    public function a_refused_presence_subscription_reveals_no_one(): void
    {
        $member = $this->opened('1.1');
        $this->subscribe($member, 'presence-online', $this->presenceData(3, 11));
        $member->received = '';

        $spare = $this->opened('1.2');
        $this->manager->terminateUserConnections(2);
        $revokedTokenSpare = $this->opened('1.3');
        $this->manager->terminateCredentialConnections(['token:12']);

        $this->assertFalse($this->subscribe($spare, 'presence-online', $this->presenceData(2, 10)));
        $this->assertFalse($this->subscribe($revokedTokenSpare, 'presence-online', $this->presenceData(4, 12)));

        $this->assertSame('', $spare->received);
        $this->assertSame('', $revokedTokenSpare->received);
        $this->assertSame('', $member->received, 'The other members never see it join or leave.');
        $this->assertSame(['1.1'], $this->manager->find('presence-online')->socketIds());
    }

    #[Test]
    public function a_refused_private_subscription_is_not_acknowledged(): void
    {
        $spare = $this->opened('1.2');
        $this->manager->terminateCredentialConnections(['token:10']);

        $this->assertFalse($this->subscribe($spare, 'private-typing=5', $this->binding(2, 10)));
        $this->assertStringNotContainsString('subscription_succeeded', $spare->received);
        $this->assertSame(['token:10'], $this->manager->takeNewCredentials(), 'Checked again, in case the daemon got it wrong.');
    }

    #[Test]
    public function a_declined_socket_is_told_once_the_revocation_is_confirmed(): void
    {
        $this->manager->terminateCredentialConnections(['token:10']);
        $declined = $this->opened('1.2');
        $this->assertFalse($this->subscribe($declined, 'private-user=2', $this->binding(2, 10)));
        $this->assertFalse($this->subscribe($declined, 'private-typing=5', $this->binding(2, 10)));
        $declined->received = '';

        // The recheck finds it revoked.
        $this->manager->terminateCredentialConnections($this->manager->takeNewCredentials());

        $errors = array_values(array_filter(
            array_map(fn (string $frame): mixed => json_decode($frame, true), preg_split('/(?<=\})(?=\{"event")/', $declined->received)),
            fn (array $frame): bool => ($frame['event'] ?? null) === 'pusher:subscription_error'
        ));
        $this->assertEqualsCanonicalizing(['private-user=2', 'private-typing=5'], array_column($errors, 'channel'));
        $this->assertSame(403, json_decode($errors[0]['data'], true)['status']);
        $this->assertNull($declined->closedWith, 'Not closed, so it does not reconnect with the same credential.');
    }

    #[Test]
    public function a_socket_declined_by_mistake_is_told_to_reconnect(): void
    {
        $this->manager->terminateCredentialConnections(['token:10']);
        $declined = $this->opened('1.2');
        $this->assertFalse($this->subscribe($declined, 'private-user=2', $this->binding(2, 10)));

        $this->manager->credentialsValid(['token:10']);

        $this->assertSame(4200, $declined->closedWith);
    }

    #[Test]
    public function a_revoked_token_is_forgotten_after_ten_minutes_even_while_older_sockets_stay_open(): void
    {
        $this->opened('1.1');
        $this->manager->terminateCredentialConnections(['token:10', 'token:11']);
        (fn () => $this->revokedCredentials['token:10'] = hrtime(true) - 601 * 1_000_000_000)->call($this->manager);
        (fn (): int => $this->openedAt['1.1'] = 0)->call($this->manager);

        $this->manager->pruneTerminations();

        $this->assertSame(['token:11'], array_keys((fn () => $this->revokedCredentials)->call($this->manager)));
    }

    #[Test]
    public function identical_pushes_in_the_same_second_are_both_delivered(): void
    {
        $listener = $this->connection('1.1');
        $this->manager->subscribeToChannel($listener, 'public', new stdClass());
        $timestamp = time();

        $this->signedRequest(TriggerEvent::class, '/apps/'.self::APP_ID.'/events', json_encode(['name' => 'liked', 'channels' => ['public'], 'data' => '{}']), $timestamp);
        $this->signedRequest(TriggerEvent::class, '/apps/'.self::APP_ID.'/events', json_encode(['name' => 'liked', 'channels' => ['public'], 'data' => '{}']), $timestamp);

        $this->assertSame(2, substr_count($listener->received, '"event":"liked"'));
    }

    #[Test]
    public function an_unsigned_request_terminates_nothing(): void
    {
        $victim = $this->subscribedAs('1.1', 7);

        $response = $this->callTerminate(7, [], 'not-the-secret');

        $this->assertStringStartsWith('HTTP/1.1 400', $response);
        $this->assertNull($victim->closedWith);
    }

    #[Test]
    public function a_socket_that_never_joined_its_user_channel_is_terminated_with_the_user(): void
    {
        $socket = $this->opened('1.1');
        $this->subscribe($socket, 'private-typing=5', $this->binding(2, 10));
        $guest = $this->opened('1.2');
        $this->subscribe($guest, 'private-typing=5');

        $this->manager->terminateUserConnections(2);

        $this->assertSame(4200, $socket->closedWith);
        $this->assertNull($guest->closedWith, 'A guest has no session to revoke.');
        $this->assertSame(['1.2'], $this->manager->find('private-typing=5')->socketIds());
    }

    #[Test]
    public function a_socket_that_never_joined_its_user_channel_is_terminated_with_its_token(): void
    {
        $socket = $this->opened('1.1');
        $this->subscribe($socket, 'private-typing=5', $this->binding(2, 10));

        $this->assertSame(['token:10'], $this->manager->credentialsInUse());

        $this->manager->terminateCredentialConnections(['token:10']);

        $this->assertSame(4200, $socket->closedWith);
        $this->assertSame([], $this->manager->credentialsInUse());
    }

    #[Test]
    public function a_socket_opened_before_a_termination_cannot_join_any_private_channel_as_that_user(): void
    {
        $spare = $this->opened('1.9');
        $this->manager->terminateUserConnections(2);

        $this->assertFalse($this->subscribe($spare, 'private-typing=5', $this->binding(2, 10)));
        $this->assertSame(4200, $spare->closedWith);
        $this->assertNull($this->manager->find('private-typing=5'));
    }

    #[Test]
    public function a_signature_bound_to_a_revoked_token_is_refused_on_any_private_channel(): void
    {
        $spare = $this->opened('1.2');
        $this->manager->terminateCredentialConnections(['token:10']);

        $this->assertFalse($this->subscribe($spare, 'private-typing=5', $this->binding(2, 10)));
        $this->assertNull($spare->closedWith);
        $this->assertNull($this->manager->find('private-typing=5'));
    }

    #[Test]
    public function leaving_one_channel_keeps_the_binding_of_the_others(): void
    {
        $socket = $this->subscribedAs('1.1', 2, ['private-typing=5'], token: 10);

        $this->manager->unsubscribeFromChannel($socket, 'private-typing=5', new stdClass());
        $this->assertSame(['token:10'], $this->manager->credentialsInUse());

        $this->manager->unsubscribeFromChannel($socket, 'private-user=2', new stdClass());
        $this->assertSame([], $this->manager->credentialsInUse());
    }

    #[Test]
    public function a_presence_member_is_terminated_with_the_user_and_with_its_token(): void
    {
        $byUser = $this->opened('1.1');
        $this->assertTrue($this->subscribe($byUser, 'presence-online', $this->presenceData(2, 10)));
        $byToken = $this->opened('1.2');
        $this->assertTrue($this->subscribe($byToken, 'presence-online', $this->presenceData(3, 11)));

        $this->assertEqualsCanonicalizing(['token:10', 'token:11'], $this->manager->credentialsInUse());

        $this->manager->terminateUserConnections(2);
        $this->manager->terminateCredentialConnections(['token:11']);

        $this->assertSame(4200, $byUser->closedWith);
        $this->assertSame(4200, $byToken->closedWith);
    }

    #[Test]
    public function other_presence_members_are_not_told_a_members_credential(): void
    {
        $watcher = $this->opened('1.1');
        $this->subscribe($watcher, 'presence-online', $this->presenceData(3, 11));
        $watcher->received = '';

        $this->subscribe($this->opened('1.2'), 'presence-online', $this->presenceData(2, 10));
        $this->subscribe($this->opened('1.4'), 'presence-online', json_encode(['user_id' => '5', 'user_info' => ['displayName' => 'User 5'], 'apiKey' => 7]));
        $joiner = $this->opened('1.3');
        $this->subscribe($joiner, 'presence-online', $this->presenceData(4, 12));

        $this->assertStringContainsString('member_added', $watcher->received);
        $this->assertStringContainsString('User 2', $watcher->received);
        $this->assertStringContainsString('User 5', $watcher->received);
        $this->assertStringNotContainsString('token', $watcher->received);
        $this->assertStringNotContainsString('apiKey', $watcher->received);
        $this->assertStringNotContainsString('token', $joiner->received);
        $this->assertStringNotContainsString('apiKey', $joiner->received);
    }

    #[Test]
    public function a_member_who_joins_a_presence_channel_twice_leaves_it_once(): void
    {
        $watcher = $this->opened('1.1');
        $this->subscribe($watcher, 'presence-online', $this->presenceData(3, 11));

        $member = $this->opened('1.2');
        $this->subscribe($member, 'presence-online', $this->presenceData(2, 10));
        $this->subscribe($member, 'presence-online', $this->presenceData(2, 10));

        $this->manager->unsubscribeFromAllChannels($member);

        $this->assertStringContainsString('member_removed', $watcher->received);
    }

    private function opened(string $socketId): ConnectionInterface
    {
        $connection = $this->connection($socketId);
        $this->manager->connectionOpened($connection);

        return $connection;
    }

    private function subscribe(ConnectionInterface $connection, string $channel, ?string $channelData = null): bool
    {
        $payload = new stdClass();
        /** @phpstan-ignore-next-line */
        $signed = "{$connection->socketId}:$channel";

        if ($channelData !== null) {
            $payload->channel_data = $channelData;
            $signed .= ":$channelData";
        }

        $payload->auth = self::APP_KEY.':'.hash_hmac('sha256', $signed, self::APP_SECRET);

        $subscribed = null;
        $this->manager->subscribeToChannel($connection, $channel, $payload)->then(function ($result) use (&$subscribed): void {
            $subscribed = $result;
        });

        return $subscribed;
    }

    /**
     * @param string[] $others further private channels to hold
     */
    private function subscribedAs(string $socketId, int $userId, array $others = [], ?int $token = null): ConnectionInterface
    {
        $connection = $this->connection($socketId);

        $this->subscribe($connection, "private-user=$userId", $this->binding($userId, $token));

        foreach ($others as $channel) {
            $this->subscribe($connection, $channel, $this->binding($userId, $token));
        }

        return $connection;
    }

    private function binding(int $userId, ?int $token): string
    {
        return json_encode(['user' => $userId, 'token' => $token]);
    }

    private function apiKeyBinding(int $userId, int $apiKey): string
    {
        return json_encode(['user' => $userId, 'apiKey' => $apiKey]);
    }

    private function presenceData(int $userId, ?int $token): string
    {
        return json_encode(['user_id' => (string) $userId, 'user_info' => ['displayName' => "User $userId"], 'token' => $token]);
    }

    private function connection(?string $socketId = null): ConnectionInterface
    {
        $connection = new class implements ConnectionInterface {
            public ?string $socketId = null;
            public ?int $closedWith = null;
            public string $received = '';

            public function send($data): void
            {
                $this->received .= $data;
            }

            public function close($code = 1000): void
            {
                $this->closedWith = $code;
            }
        };

        $connection->socketId = $socketId;

        return $connection;
    }

    /**
     * @param array<string, string> $extraQuery added unsigned, after the route parameters the router adds
     */
    private function callTerminate(int $userId, array $extraQuery = [], string $secret = self::APP_SECRET, ?int $timestamp = null): string
    {
        return $this->signedRequest(
            TerminateConnections::class,
            '/apps/'.self::APP_ID."/users/$userId/terminate_connections",
            '{}',
            $timestamp ?? time(),
            array_merge(['userId' => (string) $userId], $extraQuery),
            $secret
        );
    }

    /**
     * @param class-string<\Flarum\Realtime\Websocket\Connection\Controller> $controller
     * @param array<string, mixed> $routeQuery
     */
    private function signedRequest(string $controller, string $path, string $body, int $timestamp, array $routeQuery = [], string $secret = self::APP_SECRET): string
    {
        $params = [
            'auth_key' => self::APP_KEY,
            'auth_timestamp' => $timestamp,
            'auth_version' => '1.0',
            'body_md5' => md5($body),
        ];
        ksort($params);
        $params['auth_signature'] = hash_hmac('sha256', "POST\n$path\n".Pusher::array_implode('=', '&', $params), $secret);

        $query = array_merge(['appId' => self::APP_ID], $params, $routeQuery);

        $request = new Request('POST', "http://localhost$path?".http_build_query($query), [
            'Content-Type' => 'application/json',
            'Content-Length' => (string) strlen($body),
        ], $body);

        $handler = new $controller($this->manager, new Pusher(self::APP_KEY, self::APP_SECRET, self::APP_ID));
        $http = $this->connection();

        try {
            $handler->onOpen($http, $request);
        } catch (\Exception $e) {
            $handler->onError($http, $e);
        }

        return $http->received;
    }
}
