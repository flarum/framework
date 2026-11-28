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

class HttpServer extends \Ratchet\Http\HttpServer
{
    /**
     * Create a new server instance.
     *
     * @param  \Ratchet\Http\HttpServerInterface  $component
     * @param  int  $maxRequestSize
     * @return void
     */
    public function __construct(HttpServerInterface $component, int $maxRequestSize = 4096)
    {
        parent::__construct($component);

        $this->_reqParser->maxSize = $maxRequestSize;
    }

    /**
     * Ratchet's IoServer catches only \Exception here, so an \Error raised by
     * client input would end the daemon for every connection.
     */
    public function onMessage(ConnectionInterface $from, $msg): void
    {
        try {
            parent::onMessage($from, $msg);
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
