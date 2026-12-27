<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Websocket;

use Flarum\Realtime\Websocket\Server\Backlog;
use Flarum\Realtime\Websocket\Server\ClientConnection;
use Flarum\Realtime\Websocket\Server\IoServer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Socket\Connection;
use React\Socket\ServerInterface;

/**
 * Over a real pair of sockets: how much a client leaves unread shows only there.
 */
final class ClientConnectionTest extends TestCase
{
    private LoopInterface $loop;

    /** @var resource */
    private $client;

    private ClientConnection $connection;

    private Backlog $backlog;

    private string $received = '';

    private bool $closed = false;

    protected function setUp(): void
    {
        parent::setUp();

        Loop::set($this->loop = new StreamSelectLoop());

        [$server, $this->client] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($this->client, false);

        $this->backlog = new Backlog(4 * 1024 * 1024);
        $this->connection = new ClientConnection(new Connection($server, $this->loop), $this->backlog, 0.1);
        $this->connection->on('data', function (string $data): void {
            $this->received .= $data;
        });
        $this->connection->on('close', function (): void {
            $this->closed = true;
        });
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        fclose($this->client);

        parent::tearDown();
    }

    private function runFor(float $seconds): void
    {
        $this->loop->addTimer($seconds, fn () => $this->loop->stop());
        $this->loop->run();
    }

    private function readAll(int $length): string
    {
        $read = '';
        $timer = $this->loop->addPeriodicTimer(0.001, function () use (&$read, $length): void {
            $read .= stream_get_contents($this->client);

            if (strlen($read) >= $length) {
                $this->loop->stop();
            }
        });
        $timeout = $this->loop->addTimer(5, fn () => $this->loop->stop());
        $this->loop->run();
        $this->loop->cancelTimer($timer);
        $this->loop->cancelTimer($timeout);

        return $read;
    }

    #[Test]
    public function a_client_is_not_listened_to_until_it_reads_what_it_was_sent(): void
    {
        $sent = str_repeat('a', 1024 * 1024);
        $this->connection->write($sent);
        fwrite($this->client, 'more');
        $this->runFor(0.02);

        $this->assertSame('', $this->received);

        $this->assertSame($sent, $this->readAll(strlen($sent)));
        $this->runFor(0.02);

        $this->assertSame('more', $this->received);
        $this->assertFalse($this->closed);
    }

    #[Test]
    public function a_client_that_is_behind_is_disconnected_once_too_much_is_unread_in_total(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $this->connection->write(str_repeat('a', 64 * 1024));
        }

        $this->assertLessThanOrEqual(4 * 1024 * 1024, $this->backlog->bytes);
        $this->runFor(0.001);

        $this->assertTrue($this->closed);
        $this->assertSame(0, $this->backlog->bytes);
    }

    #[Test]
    public function a_client_that_stops_reading_is_disconnected_without_anything_more_being_sent(): void
    {
        $this->connection->write(str_repeat('a', 1024 * 1024));
        $this->runFor(0.02);
        $this->assertFalse($this->closed);

        $this->runFor(0.15);
        $this->assertTrue($this->closed);
        $this->assertSame(0, $this->backlog->bytes);
    }

    #[Test]
    public function a_slow_client_gets_a_large_message_and_what_follows_it(): void
    {
        $this->connection->write($large = str_repeat('a', 2 * 1024 * 1024));
        $this->connection->write('small');

        $read = '';
        $this->loop->addPeriodicTimer(0.005, function () use (&$read): void {
            $read .= fread($this->client, 32 * 1024);
        });
        $start = microtime(true);

        while (strlen($read) < strlen($large) + 5 && microtime(true) - $start < 5) {
            $this->runFor(0.02);
        }

        $this->assertGreaterThan(0.1, microtime(true) - $start, 'It took longer than a client may stop reading for.');
        $this->assertSame(md5($large.'small'), md5($read));
        $this->assertFalse($this->closed);
        $this->assertSame(0, $this->backlog->bytes);
    }

    #[Test]
    public function a_client_that_keeps_reading_stays_connected(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $this->connection->write($sent = str_repeat('a', 64 * 1024));
            $this->assertSame($sent, $this->readAll(strlen($sent)));
        }

        $this->assertFalse($this->closed);
    }

    #[Test]
    public function a_closing_connection_does_not_wait_forever_to_be_read(): void
    {
        $this->connection->write(str_repeat('a', 1024 * 1024));
        $this->connection->end();
        $this->runFor(0.01);
        $this->assertFalse($this->closed);

        $this->runFor(0.15);
        $this->assertTrue($this->closed);
    }

    #[Test]
    public function a_closing_connection_still_delivers_what_it_was_sent(): void
    {
        $this->connection->write($sent = str_repeat('a', 1024 * 1024));
        $this->connection->end('bye');

        $this->assertSame(md5($sent.'bye'), md5($this->readAll(strlen($sent) + 3)));
        $this->runFor(0.02);
        $this->assertTrue($this->closed);
    }

    #[Test]
    public function the_server_limits_the_connections_it_accepts(): void
    {
        $app = $this->createMock(MessageComponentInterface::class);
        $app->expects($this->once())->method('onMessage')->with($this->anything(), 'first');

        [$server, $client] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $connection = null;
        $app->method('onOpen')->willReturnCallback(function (ConnectionInterface $opened) use (&$connection): void {
            $connection = $opened;
        });

        (new IoServer($app, $this->createStub(ServerInterface::class), $this->loop))->handleConnect(new Connection($server, $this->loop));

        fwrite($client, 'first');
        $this->runFor(0.01);
        $connection->send(str_repeat('a', 1024 * 1024));
        fwrite($client, 'second');
        $this->runFor(0.01);

        fclose($client);
    }
}
