<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Server;

use Psr\Log\LoggerInterface;
use Ratchet\ConnectionInterface;
use Ratchet\Http\HttpServerInterface;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use WeakMap;

class HttpServer extends \Ratchet\Http\HttpServer
{
    /**
     * @var WeakMap<ConnectionInterface, TimerInterface>
     */
    protected WeakMap $timers;

    /**
     * @param int $maxRequestSize in bytes, of the headers and whatever of the body arrives with them
     * @param float $requestTimeout seconds a client has to send its whole request
     */
    public function __construct(HttpServerInterface $component, int $maxRequestSize = 4096, protected float $requestTimeout = 30)
    {
        parent::__construct($component);

        $this->_reqParser = new HttpRequestParser();
        $this->_reqParser->maxSize = $maxRequestSize;
        $this->timers = new WeakMap();
    }

    public function onOpen(ConnectionInterface $conn): void
    {
        parent::onOpen($conn);

        $this->timers[$conn] = Loop::addTimer($this->requestTimeout, fn () => $conn->close());
    }

    public function onClose(ConnectionInterface $conn): void
    {
        $this->stopTimer($conn);

        parent::onClose($conn);
    }

    protected function stopTimer(ConnectionInterface $conn): void
    {
        if (isset($this->timers[$conn])) {
            Loop::cancelTimer($this->timers[$conn]);
            unset($this->timers[$conn]);
        }
    }

    /**
     * Ratchet's IoServer catches only \Exception here, so an \Error raised by
     * client input would end the daemon for every connection.
     */
    public function onMessage(ConnectionInterface $from, $msg): void
    {
        try {
            parent::onMessage($from, $msg);

            // Set once the request became a websocket, which stays open.
            if (isset($from->WebSocket)) {
                $this->stopTimer($from);
            }
        } catch (\Error $e) { // @phpstan-ignore catch.neverThrown
            $from->close();

            try {
                resolve(LoggerInterface::class)->warning('Realtime: closed a connection after an error handling its input: '.$e->getMessage());
            } catch (\Throwable) {
                // Logging is best-effort; an exception here would reach Ratchet for a connection already gone.
            }
        }
    }
}
