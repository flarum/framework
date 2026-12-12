<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Listener;

use Carbon\Carbon;
use Flarum\Foundation\Event\ClearingCache;
use Flarum\Realtime\Websocket\Console\HaltCommand;
use Illuminate\Contracts\Cache\Repository;

/**
 * Clearing the cache also clears a halt signal set earlier (for example by a
 * migration during an update), so set it again once the flush is done.
 */
class RestartServerOnCacheClear
{
    public function __construct(
        protected Repository $cache
    ) {
    }

    public function handle(ClearingCache $event): void
    {
        $this->cache->put(HaltCommand::KEY, Carbon::now());
    }
}
