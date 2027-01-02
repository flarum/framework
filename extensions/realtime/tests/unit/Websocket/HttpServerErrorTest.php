<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Websocket;

use Flarum\Realtime\Websocket\Server\HttpServer;
use Flarum\Realtime\Websocket\Server\QueryParams;
use GuzzleHttp\Psr7\Request;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Ratchet\ConnectionInterface;
use Ratchet\Http\HttpServerInterface;
use React\EventLoop\Loop;
use React\EventLoop\StreamSelectLoop;

/**
 * Ratchet's IoServer catches only \Exception around a component, so an \Error
 * raised while handling client input would end the daemon for every user.
 */
final class HttpServerErrorTest extends TestCase
{
    private const REQUEST = "GET /app/key HTTP/1.1\r\nHost: localhost\r\n\r\n";

    protected function setUp(): void
    {
        parent::setUp();

        // React's own would run its timers when the test process ends.
        Loop::set(new StreamSelectLoop());

        $container = new Container();
        $container->instance(LoggerInterface::class, new NullLogger());
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    private function connection(): ConnectionInterface
    {
        return new #[\AllowDynamicProperties] class implements ConnectionInterface {
            public bool $closed = false;

            public function send($data): ConnectionInterface
            {
                return $this;
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };
    }

    private function server(?\Throwable $onOpen = null, ?\Throwable $onMessage = null): HttpServer
    {
        return new HttpServer(new class($onOpen, $onMessage) implements HttpServerInterface {
            public function __construct(private readonly ?\Throwable $onOpenThrows, private readonly ?\Throwable $onMessageThrows)
            {
            }

            public function onOpen(ConnectionInterface $conn, ?RequestInterface $request = null): void
            {
                if ($this->onOpenThrows) {
                    throw $this->onOpenThrows;
                }
            }

            public function onMessage(ConnectionInterface $from, $msg): void
            {
                if ($this->onMessageThrows) {
                    throw $this->onMessageThrows;
                }
            }

            public function onClose(ConnectionInterface $conn): void
            {
            }

            public function onError(ConnectionInterface $conn, \Exception $e): void
            {
            }
        });
    }

    #[Test]
    public function an_error_while_opening_a_request_closes_only_that_connection(): void
    {
        $server = $this->server(onOpen: new \TypeError('handshake'));
        $connection = $this->connection();

        $server->onOpen($connection);
        $server->onMessage($connection, self::REQUEST);

        $this->assertTrue($connection->closed);
    }

    #[Test]
    public function an_error_while_handling_a_frame_closes_only_that_connection(): void
    {
        $server = $this->server(onMessage: new \TypeError('frame'));
        $connection = $this->connection();

        $server->onOpen($connection);
        $server->onMessage($connection, self::REQUEST);
        $this->assertFalse($connection->closed);

        $server->onMessage($connection, 'frame');

        $this->assertTrue($connection->closed);
    }

    #[Test]
    public function the_connection_is_closed_even_if_logging_fails(): void
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willThrowException(new \RuntimeException('log not writable'));
        Container::getInstance()->instance(LoggerInterface::class, $logger);

        $server = $this->server(onOpen: new \TypeError('handshake'));
        $connection = $this->connection();
        $server->onOpen($connection);

        $server->onMessage($connection, self::REQUEST);

        $this->assertTrue($connection->closed);
    }

    #[Test]
    public function an_exception_still_reaches_ratchets_error_handling(): void
    {
        $server = $this->server(onOpen: new \RuntimeException('handled by onError'));
        $connection = $this->connection();
        $server->onOpen($connection);

        $this->expectException(\RuntimeException::class);

        $server->onMessage($connection, self::REQUEST);
    }

    #[Test]
    public function a_query_parameter_sent_as_a_list_reads_as_empty(): void
    {
        $query = QueryParams::create(new Request('GET', '/app/x?appKey[]=a'));

        $this->assertSame('', $query->get('appKey'));
    }
}
