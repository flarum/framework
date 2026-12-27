<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Websocket;

use Flarum\Realtime\Websocket\Server\HttpServer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Ratchet\ConnectionInterface;
use Ratchet\Http\HttpServerInterface;
use React\EventLoop\Loop;
use React\EventLoop\StreamSelectLoop;

final class RequestTimeoutTest extends TestCase
{
    private HttpServer $server;

    private ConnectionInterface $connection;

    protected function setUp(): void
    {
        parent::setUp();

        Loop::set(new StreamSelectLoop());

        $app = new class implements HttpServerInterface {
            public function onOpen(ConnectionInterface $conn, ?RequestInterface $request = null): void
            {
                if ($request?->getUri()->getPath() === '/app/key') {
                    /** @phpstan-ignore-next-line */
                    $conn->WebSocket = new \stdClass();
                }
            }

            public function onMessage(ConnectionInterface $from, $msg): void
            {
            }

            public function onClose(ConnectionInterface $conn): void
            {
            }

            public function onError(ConnectionInterface $conn, \Exception $e): void
            {
            }
        };

        $this->connection = new #[\AllowDynamicProperties] class implements ConnectionInterface {
            public bool $closed = false;

            public function send($data): static
            {
                return $this;
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };

        $this->server = new HttpServer($app, 256 * 1024, 0.01);
        $this->server->onOpen($this->connection);
    }

    private function wait(): void
    {
        Loop::addTimer(0.03, fn () => Loop::stop());
        Loop::run();
    }

    #[Test]
    public function a_connection_that_never_finishes_its_headers_is_closed(): void
    {
        $this->server->onMessage($this->connection, "GET /app/key HTTP/1.1\r\n");
        $this->wait();

        $this->assertTrue($this->connection->closed);
    }

    #[Test]
    public function a_connection_that_never_finishes_its_body_is_closed(): void
    {
        $this->server->onMessage($this->connection, "POST /apps/1/events HTTP/1.1\r\nHost: localhost\r\nContent-Length: 10\r\n\r\nabc");
        $this->wait();

        $this->assertTrue($this->connection->closed);
    }

    #[Test]
    public function a_websocket_stays_open(): void
    {
        $this->server->onMessage($this->connection, "GET /app/key HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $this->wait();

        $this->assertFalse($this->connection->closed);
    }

    #[Test]
    public function a_connection_closed_in_time_is_left_alone(): void
    {
        $this->server->onClose($this->connection);
        $this->wait();

        $this->assertFalse($this->connection->closed);
    }
}
