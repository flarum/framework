<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Server;

use Psr\Http\Message\RequestInterface;
use Ratchet\ConnectionInterface;
use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\FrameInterface;
use Ratchet\RFC6455\Messaging\MessageInterface;
use Ratchet\WebSocket\MessageComponentInterface;

/**
 * Limits the messages clients send, in size and in number of fragments. Left to
 * itself Ratchet allows a message a quarter of PHP's memory limit, or any size
 * without one, and any number of fragments.
 */
class WsServer extends \Ratchet\WebSocket\WsServer
{
    /**
     * @param MessageComponentInterface $component
     * @param int $maxMessageSize in bytes
     */
    public function __construct(protected MessageComponentInterface $component, protected int $maxMessageSize)
    {
        parent::__construct($component, $maxMessageSize, $maxMessageSize);
    }

    public function onOpen(ConnectionInterface $conn, ?RequestInterface $request = null): void
    {
        parent::onOpen($conn, $request);

        // Only needed to accept the connection, and it can take far more memory than it had bytes.
        /** @phpstan-ignore-next-line */
        $conn->httpRequest = null;

        if (! $this->connections->offsetExists($conn)) {
            return;
        }

        $context = $this->connections[$conn];
        $client = $context->connection;

        // Ratchet has no option for the buffer it reads a connection's messages with.
        $context->buffer = new MessageBuffer(
            new CloseFrameChecker(),
            fn (MessageInterface $message) => $this->component->onMessage($client, $message),
            fn (FrameInterface $frame) => $this->onControlFrame($frame, $client),
            fn () => $client->close(Frame::CLOSE_TOO_BIG),
            $this->maxMessageSize
        );
    }
}
