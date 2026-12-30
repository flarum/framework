<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Websocket;

use Flarum\Realtime\Websocket\Api\ChannelRegistry;
use Flarum\Realtime\Websocket\Channel\Channel;
use Flarum\Realtime\Websocket\Channel\Manager;
use Flarum\Realtime\Websocket\IndexTypingPresence;
use Flarum\Realtime\Websocket\Message\Factory;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ratchet\ConnectionInterface;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\Message;
use Ratchet\RFC6455\Messaging\MessageInterface;

/**
 * Drives the real websocket entry point — Factory::forMessage(...)->respond() —
 * with raw client payloads, reproducing the reported injection scenarios end to
 * end (frame routing + authorization), not just the Message logic in isolation
 * (see MessageTest). This guards against a regression that re-routes non-pusher:
 * frames around the authorization gate.
 */
final class FactoryRoutingTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();
        $this->container = new Container();
        Container::setInstance($this->container);

        $registry = new ChannelRegistry(new NullLogger());
        $registry->addPrivate('user', fn (): bool => true, clientEvents: true);
        $registry->addPrivate('typing', fn (): bool => true, clientEvents: true);
        $this->container->instance(ChannelRegistry::class, $registry);
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    private function connection(string $socketId): ConnectionInterface
    {
        $connection = new class implements ConnectionInterface {
            public ?string $socketId = null;

            public function send($data): void
            {
            }

            public function close(): void
            {
            }
        };

        $connection->socketId = $socketId;

        return $connection;
    }

    private function frame(array $payload): MessageInterface
    {
        return $this->rawFrame(json_encode($payload));
    }

    private function rawFrame(string $json): MessageInterface
    {
        $message = $this->createStub(MessageInterface::class);
        $message->method('getPayload')->willReturn($json);

        return $message;
    }

    /**
     * @return array{0: Manager, 1: Channel}
     */
    private function managerWithChannel(string $name, bool $senderSubscribed, ConnectionInterface $sender): array
    {
        $channel = $this->getMockBuilder(Channel::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['hasConnection', 'broadcastToEveryoneExcept'])
            ->getMock();

        $channel->method('hasConnection')
            ->willReturnCallback(fn (ConnectionInterface $c): bool => $senderSubscribed && $c === $sender);

        $manager = $this->createStub(Manager::class);
        $manager->method('find')
            ->willReturnCallback(fn (string $c) => $c === $name ? $channel : null);

        return [$manager, $channel];
    }

    #[Test]
    public function forged_notification_into_private_channel_is_dropped_via_the_entry_point(): void
    {
        // The exact attack from the report: an unsubscribed connection routes a
        // non-pusher: `notification` frame at someone else's private channel.
        $attacker = $this->connection('9.9');
        [$manager, $channel] = $this->managerWithChannel('private-user=1', false, $attacker);

        $channel->expects($this->never())->method('broadcastToEveryoneExcept');

        $frame = $this->frame([
            'event' => 'notification',
            'channel' => 'private-user=1',
            'data' => json_encode(['data' => ['type' => 'notifications']]),
        ]);

        Factory::forMessage($frame, $attacker, $manager)->respond();
    }

    #[Test]
    public function legitimate_client_event_routes_through_and_broadcasts(): void
    {
        $sender = $this->connection('1.1');
        [$manager, $channel] = $this->managerWithChannel('private-user=1', true, $sender);

        $channel->expects($this->once())->method('broadcastToEveryoneExcept');

        $frame = $this->frame([
            'event' => 'client-something',
            'channel' => 'private-user=1',
            'data' => [],
        ]);

        Factory::forMessage($frame, $sender, $manager)->respond();
    }

    #[Test]
    public function forged_client_typing_does_not_reach_index_presence_via_the_entry_point(): void
    {
        $attacker = $this->connection('9.9');
        [$manager, $channel] = $this->managerWithChannel('private-typing=42', false, $attacker);

        $channel->expects($this->never())->method('broadcastToEveryoneExcept');

        $presence = $this->createMock(IndexTypingPresence::class);
        $presence->expects($this->never())->method('touch');
        $this->container->instance(IndexTypingPresence::class, $presence);

        $frame = $this->frame([
            'event' => 'client-typing',
            'channel' => 'private-typing=42',
            'data' => [],
        ]);

        Factory::forMessage($frame, $attacker, $manager)->respond();
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedProtocolFrames(): iterable
    {
        yield 'subscribe with string data' => [['event' => 'pusher:subscribe', 'data' => 'x']];
        yield 'unsubscribe with string data' => [['event' => 'pusher:unsubscribe', 'data' => 'x']];
        yield 'subscribe with no data' => [['event' => 'pusher:subscribe']];
        yield 'subscribe with array channel' => [['event' => 'pusher:subscribe', 'data' => ['channel' => ['a', 'b']]]];
        yield 'subscribe with missing channel' => [['event' => 'pusher:subscribe', 'data' => ['auth' => 'x']]];
        yield 'event is an array' => [['event' => ['x'], 'data' => []]];
        yield 'channel_data is an object' => [['event' => 'pusher:subscribe', 'data' => ['channel' => 'presence-x', 'auth' => 'a:b', 'channel_data' => ['id' => 1]]]];
        yield 'auth is an object' => [['event' => 'pusher:subscribe', 'data' => ['channel' => 'private-x', 'auth' => ['a' => 'b']]]];
        yield 'a method that is not a protocol handler' => [['event' => 'pusher:respond', 'data' => ['channel' => 'public']]];
    }

    #[Test]
    #[DataProvider('malformedProtocolFrames')]
    public function malformed_protocol_frame_is_dropped_without_crashing(array $payload): void
    {
        $connection = $this->connection('1.1');

        $manager = $this->createMock(Manager::class);
        $manager->expects($this->never())->method('subscribeToChannel');
        $manager->expects($this->never())->method('unsubscribeFromChannel');

        Factory::forMessage($this->frame($payload), $connection, $manager)->respond();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonObjectFrames(): iterable
    {
        yield 'json string scalar' => ['"x"'];
        yield 'json null' => ['null'];
        yield 'json number' => ['123'];
        yield 'json array' => ['["pusher:subscribe"]'];
        yield 'not json at all' => ['this is not json'];
    }

    #[Test]
    #[DataProvider('nonObjectFrames')]
    public function non_object_frame_is_handled_without_crashing(string $json): void
    {
        $connection = $this->connection('1.1');

        $manager = $this->createMock(Manager::class);
        $manager->expects($this->never())->method('subscribeToChannel');

        Factory::forMessage($this->rawFrame($json), $connection, $manager)->respond();
    }

    #[Test]
    public function well_formed_subscribe_frame_still_dispatches_to_the_manager(): void
    {
        $connection = $this->connection('1.1');

        $manager = $this->createMock(Manager::class);
        $manager->expects($this->once())
            ->method('subscribeToChannel')
            ->with($connection, 'private-user=1', $this->anything());

        $frame = $this->frame([
            'event' => 'pusher:subscribe',
            'data' => ['channel' => 'private-user=1', 'auth' => 'key:sig'],
        ]);

        Factory::forMessage($frame, $connection, $manager)->respond();
    }

    #[Test]
    public function unknown_protocol_events_leave_nothing_behind(): void
    {
        $connection = $this->connection('1.1');
        $manager = $this->createStub(Manager::class);
        $before = memory_get_usage();

        for ($i = 0; $i < 200; $i++) {
            $message = new Message();
            $message->addFrame(new Frame(json_encode(['event' => "pusher:$i".str_repeat('a', 10000)])));
            Factory::forMessage($message, $connection, $manager)->respond();
        }

        // Together they are 2 MB.
        $this->assertLessThan(1024 * 1024, memory_get_usage() - $before);
    }
}
