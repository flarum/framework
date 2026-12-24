<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Websocket;

use Flarum\Realtime\Websocket\Server\HttpServer;
use Flarum\Realtime\Websocket\Server\WsServer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Ratchet\ConnectionInterface;
use Ratchet\Http\Router;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\MessageInterface;
use Ratchet\WebSocket\MessageComponentInterface;
use React\EventLoop\Loop;
use React\EventLoop\StreamSelectLoop;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The server stack as `realtime:serve` assembles it, from raw bytes to a
 * message, so an incompatible Ratchet release shows here.
 */
final class HandshakeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // React's own would run its timers when the test process ends.
        Loop::set(new StreamSelectLoop());
    }

    #[Test]
    public function a_client_can_connect_and_send_a_message(): void
    {
        $component = new class implements MessageComponentInterface {
            /** @var string[] */
            public array $received = [];

            public function onOpen(ConnectionInterface $conn): void
            {
            }

            public function onClose(ConnectionInterface $conn): void
            {
            }

            public function onError(ConnectionInterface $conn, \Exception $e): void
            {
                throw $e;
            }

            public function onMessage(ConnectionInterface $conn, MessageInterface $msg): void
            {
                $this->received[] = $msg->getPayload();
            }
        };

        $connection = new #[\AllowDynamicProperties] class implements ConnectionInterface {
            public string $sent = '';
            public bool $closed = false;

            public function send($data): static
            {
                $this->sent .= $data;

                return $this;
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };

        $routes = new RouteCollection();
        $routes->add('app', new Route('/app/{appKey}', ['_controller' => new WsServer($component, 1024)], methods: ['GET']));

        $server = new HttpServer(new Router(new UrlMatcher($routes, new RequestContext())));

        $server->onOpen($connection);
        $server->onMessage($connection, implode("\r\n", [
            'GET /app/key?protocol=7 HTTP/1.1',
            'Host: localhost:6001',
            'Upgrade: websocket',
            'Connection: Upgrade',
            'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==',
            'Sec-WebSocket-Version: 13',
            'Origin: http://localhost',
            "\r\n",
        ]));

        $this->assertStringStartsWith('HTTP/1.1 101 ', $connection->sent);
        // The answer RFC 6455, section 1.3, gives for this key.
        $this->assertStringContainsString('Sec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=', $connection->sent);

        $server->onMessage($connection, (new Frame('{"event":"pusher:ping"}'))->maskPayload()->getContents());

        $this->assertSame(['{"event":"pusher:ping"}'], $component->received);
        $this->assertFalse($connection->closed);
        $this->assertNull($connection->httpRequest);
    }
}
