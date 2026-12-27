<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Server;

use Ratchet\MessageComponentInterface;
use React\EventLoop\LoopInterface;
use React\Socket\ConnectionInterface;
use React\Socket\ServerInterface;

class IoServer extends \Ratchet\Server\IoServer
{
    protected Backlog $backlog;

    public function __construct(MessageComponentInterface $app, ServerInterface $socket, ?LoopInterface $loop = null)
    {
        $this->backlog = new Backlog();

        parent::__construct($app, $socket, $loop);
    }

    /**
     * @param ConnectionInterface $conn
     */
    public function handleConnect($conn): void
    {
        parent::handleConnect(new ClientConnection($conn, $this->backlog));
    }
}
