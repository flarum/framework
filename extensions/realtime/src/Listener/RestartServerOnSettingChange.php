<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Listener;

use Carbon\Carbon;
use Flarum\Realtime\Websocket\Console\HaltCommand;
use Flarum\Settings\Event\Saved;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Str;

/**
 * The websocket server is a long-running process that reads its settings once,
 * so admin changes to realtime settings (e.g. enabling restricted-tag index
 * typing) and to the token lifetimes it checks sockets against are not picked
 * up until it restarts. When one changes, signal the running daemon to halt —
 * the same mechanism the `realtime:halt` command and extension-toggle watcher
 * use — and the process supervisor brings it back up with the new settings.
 */
class RestartServerOnSettingChange
{
    public function __construct(
        protected Repository $cache
    ) {
    }

    public function handle(Saved $event): void
    {
        foreach (array_keys($event->settings) as $key) {
            // Only these, so unrelated saves don't drop live connections.
            if (Str::startsWith($key, ['flarum-realtime.', 'session.tokens.'])) {
                $this->cache->put(HaltCommand::KEY, Carbon::now());

                return;
            }
        }
    }
}
