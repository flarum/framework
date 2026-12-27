<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Server;

/**
 * What all clients together have yet to read. PHP ends the server when it runs
 * out of memory, so that has to be limited in total, not only for each client.
 */
class Backlog
{
    public int $bytes = 0;

    public function __construct(public readonly int $max = 32 * 1024 * 1024)
    {
    }
}
