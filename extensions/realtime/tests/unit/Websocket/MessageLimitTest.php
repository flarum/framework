<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Websocket;

use Flarum\Realtime\Websocket\Server\WsServer;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Ratchet\ConnectionInterface;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\MessageInterface;
use Ratchet\WebSocket\MessageComponentInterface;

final class MessageLimitTest extends TestCase
{
    private const int LIMIT = 1024;

    /** @var string[] */
    private array $received = [];

    private WsServer $server;

    private ConnectionInterface $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $component = new class($this->received) implements MessageComponentInterface {
            /** @param string[] $received */
            public function __construct(private array &$received)
            {
            }

            public function onOpen(ConnectionInterface $conn): void
            {
            }

            public function onClose(ConnectionInterface $conn): void
            {
            }

            public function onError(ConnectionInterface $conn, \Exception $e): void
            {
            }

            public function onMessage(ConnectionInterface $conn, MessageInterface $msg): void
            {
                $this->received[] = $msg->getPayload();
            }
        };

        $this->connection = new #[\AllowDynamicProperties] class implements ConnectionInterface {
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

        $this->server = new WsServer($component, self::LIMIT);
        $this->server->onOpen($this->connection, new Request('GET', 'http://localhost/app/key', [
            'Host' => 'localhost',
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Key' => 'dGhlIHNhbXBsZSBub25jZQ==',
            'Sec-WebSocket-Version' => '13',
        ]));
    }

    private function frame(string $payload, bool $final = true, int $opcode = Frame::OP_TEXT): string
    {
        return (new Frame($payload, $final, $opcode))->maskPayload()->getContents();
    }

    private function send(string $payload, bool $final = true, int $opcode = Frame::OP_TEXT): void
    {
        $this->server->onMessage($this->connection, $this->frame($payload, $final, $opcode));
    }

    private function assertRefusedAsTooBig(): void
    {
        $this->assertTrue($this->connection->closed);
        $this->assertStringContainsString(pack('n', Frame::CLOSE_TOO_BIG), $this->connection->sent);
    }

    #[Test]
    public function messages_within_the_limit_keep_arriving(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->send(str_repeat('a', self::LIMIT));
        }

        $this->assertCount(10, $this->received);
        $this->assertFalse($this->connection->closed);
    }

    #[Test]
    public function a_message_in_fragments_arrives_whole(): void
    {
        $this->send('ab', false);
        $this->send('cd', true, Frame::OP_CONTINUE);

        $this->assertSame(['abcd'], $this->received);
    }

    /**
     * Refused by the length it announces, without waiting for the rest.
     */
    #[Test]
    public function a_message_over_the_limit_closes_the_connection(): void
    {
        $this->server->onMessage($this->connection, substr($this->frame(str_repeat('a', self::LIMIT + 1)), 0, 200));

        $this->assertSame([], $this->received);
        $this->assertRefusedAsTooBig();
    }

    #[Test]
    public function fragments_over_the_limit_together_close_the_connection(): void
    {
        $this->send(str_repeat('a', 600), false);
        $this->send(str_repeat('a', 600), false, Frame::OP_CONTINUE);

        $this->assertRefusedAsTooBig();
    }

    #[Test]
    public function a_message_of_the_largest_size_may_come_in_small_fragments(): void
    {
        $this->send(str_repeat('a', 8), false);

        for ($i = 2; $i < self::LIMIT / 8; $i++) {
            $this->send(str_repeat('a', 8), false, Frame::OP_CONTINUE);
        }

        $this->send(str_repeat('a', 8), true, Frame::OP_CONTINUE);

        $this->assertSame([str_repeat('a', self::LIMIT)], $this->received);
        $this->assertFalse($this->connection->closed);
    }

    /**
     * An empty fragment adds nothing to a message's size, but is kept all the same.
     */
    #[Test]
    public function a_message_that_never_ends_closes_the_connection(): void
    {
        $this->send('a', false);

        for ($i = 1; $i < 128; $i++) {
            $this->send('', false, Frame::OP_CONTINUE);
        }

        $this->assertFalse($this->connection->closed);

        $this->send('', true, Frame::OP_CONTINUE);

        $this->assertRefusedAsTooBig();
        $this->assertSame([], $this->received);
    }

    #[Test]
    public function a_message_that_never_ends_is_refused_after_a_whole_one_in_the_same_read(): void
    {
        $this->server->onMessage(
            $this->connection,
            $this->frame('whole').$this->frame('a', false).str_repeat($this->frame('', false, Frame::OP_CONTINUE), 1000)
        );

        $this->assertSame(['whole'], $this->received);
        $this->assertRefusedAsTooBig();
    }

    #[Test]
    public function pings_never_count_towards_a_message(): void
    {
        for ($i = 0; $i < self::LIMIT; $i++) {
            $this->send('ping', true, Frame::OP_PING);
        }

        $this->assertFalse($this->connection->closed);

        $this->send('still here');
        $this->assertSame(['still here'], $this->received);
    }
}
