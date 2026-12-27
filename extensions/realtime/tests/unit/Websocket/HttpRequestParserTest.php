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

final class HttpRequestParserTest extends TestCase
{
    private const string START = "POST /apps/1/events HTTP/1.1\r\nHost: localhost\r\n";

    protected function setUp(): void
    {
        parent::setUp();

        // React's own would run its timers when the test process ends.
        Loop::set(new StreamSelectLoop());
    }

    #[Test]
    public function headers_that_never_end_are_refused(): void
    {
        [$sent, $body] = $this->send([self::START.'X: ', ...array_fill(0, 5, str_repeat('a', 8 * 1024))]);

        $this->assertStringStartsWith('HTTP/1.1 413 ', $sent);
        $this->assertNull($body);
    }

    #[Test]
    public function headers_that_start_with_their_end_are_limited_too(): void
    {
        [$sent] = $this->send(["\r\n\r\n", ...array_fill(0, 5, str_repeat('a', 8 * 1024))]);

        $this->assertStringStartsWith('HTTP/1.1 413 ', $sent);
    }

    #[Test]
    public function headers_that_are_too_large_are_refused_when_they_arrive_at_once(): void
    {
        [$sent, $body] = $this->send([self::START.'X: '.str_repeat('a', 40 * 1024)."\r\n\r\n"]);

        $this->assertStringStartsWith('HTTP/1.1 413 ', $sent);
        $this->assertNull($body);
    }

    #[Test]
    public function a_large_body_may_arrive_with_the_headers(): void
    {
        [$sent, $body] = $this->send([self::START."\r\n".str_repeat('a', 60 * 1024)]);

        $this->assertSame('', $sent);
        $this->assertSame(60 * 1024, strlen((string) $body));
    }

    /**
     * @param string[] $chunks
     * @return array{0: string, 1: ?string} what the client was sent, and the body the app received
     */
    private function send(array $chunks): array
    {
        $app = new class implements HttpServerInterface {
            public ?string $body = null;

            public function onOpen(ConnectionInterface $conn, ?RequestInterface $request = null): void
            {
                $this->body = (string) $request?->getBody();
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

        $server = new HttpServer($app, 256 * 1024);
        $server->onOpen($connection);

        foreach ($chunks as $chunk) {
            if (! $connection->closed) {
                $server->onMessage($connection, $chunk);
            }
        }

        return [$connection->sent, $app->body];
    }
}
