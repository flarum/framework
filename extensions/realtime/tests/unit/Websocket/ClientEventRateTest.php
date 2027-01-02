<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Websocket;

use Flarum\Foundation\Config;
use Flarum\Realtime\Websocket\Api\ChannelRegistry;
use Flarum\Realtime\Websocket\Channel\Manager;
use Flarum\Realtime\Websocket\Message\Message;
use Flarum\Realtime\Websocket\Settings;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ratchet\ConnectionInterface;
use stdClass;

final class ClientEventRateTest extends TestCase
{
    private const SECRET = 'test-app-secret';
    private const CHANNEL = 'private-probe';
    private const RATE = 10;

    private Manager $manager;

    private ConnectionInterface $listener;

    protected function setUp(): void
    {
        parent::setUp();

        $settings = $this->createStub(Settings::class);
        $settings->method('__get')->willReturnCallback(fn (string $name) => match ($name) {
            'appSecret' => self::SECRET,
            'maxConnections' => 1000,
            'maxChannelsPerConnection' => 100,
            'maxClientEventsPerSecond' => self::RATE,
            default => null,
        });

        $config = $this->createStub(Config::class);
        $config->method('url')->willReturn(new Uri('https://flarum.local'));

        $this->manager = new class($settings, $config) extends Manager {
            public int $now = 1_000_000_000;

            protected function now(): int
            {
                return $this->now;
            }
        };

        $container = new Container();
        $container->instance(Settings::class, $settings);
        $container->instance(Manager::class, $this->manager);
        Container::setInstance($container);

        $registry = new ChannelRegistry(new NullLogger());
        $registry->addPrivate('probe', fn (): bool => true, scoped: false, clientEvents: true);
        $container->instance(ChannelRegistry::class, $registry);

        $this->listener = $this->subscribed('9.9');
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    private function subscribed(string $socketId): ConnectionInterface
    {
        $connection = new class implements ConnectionInterface {
            public ?string $socketId = null;
            public int $relayed = 0;

            public function send($data): void
            {
                $this->relayed += (int) str_contains($data, 'client-probe');
            }

            public function close(): void
            {
            }
        };
        $connection->socketId = $socketId;

        $this->manager->connectionOpened($connection);
        $this->manager->subscribeToChannel($connection, self::CHANNEL, (object) [
            'auth' => 'key:'.hash_hmac('sha256', "$socketId:".self::CHANNEL, self::SECRET),
        ]);

        return $connection;
    }

    private function sendEvents(ConnectionInterface $sender, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            (new Message((object) ['event' => 'client-probe', 'channel' => self::CHANNEL, 'data' => new stdClass()], $sender, $this->manager))->respond();
        }
    }

    #[Test]
    public function events_over_the_rate_are_not_relayed(): void
    {
        $this->sendEvents($this->subscribed('1.1'), self::RATE * 10);

        $this->assertSame(self::RATE, $this->listener->relayed);
    }

    #[Test]
    public function each_connection_has_its_own_rate(): void
    {
        $this->sendEvents($this->subscribed('1.1'), self::RATE * 10);
        $this->sendEvents($this->subscribed('1.2'), 3);

        $this->assertSame(self::RATE + 3, $this->listener->relayed);
    }

    #[Test]
    public function a_connection_over_the_rate_may_send_again_shortly_after(): void
    {
        $sender = $this->subscribed('1.1');
        $this->sendEvents($sender, self::RATE * 10);

        /** @phpstan-ignore-next-line */
        $this->manager->now += 100_000_000;
        $this->sendEvents($sender, 5);

        $this->assertSame(self::RATE + 1, $this->listener->relayed);
    }

    #[Test]
    public function an_idle_connection_does_not_save_up_events(): void
    {
        $sender = $this->subscribed('1.1');
        $this->sendEvents($sender, 1);

        /** @phpstan-ignore-next-line */
        $this->manager->now += 3600 * 1_000_000_000;
        $this->sendEvents($sender, self::RATE * 10);

        $this->assertSame(1 + self::RATE, $this->listener->relayed);
    }
}
