<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Carbon\Carbon;
use Flarum\Realtime\Websocket\Console\HaltCommand;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Schema\Builder;

// Settings generates the secret itself if this has not run yet.
return [
    'up' => function (Builder $schema): void {
        $schema->getConnection()->table('settings')->insertOrIgnore([
            'key' => 'flarum-realtime.app-secret',
            'value' => bin2hex(random_bytes(32)),
        ]);

        // A running daemon keeps the secret it started with; have it restart.
        // The installer has no cache store, and no daemon to restart either.
        if (Container::getInstance()->bound('cache.store')) {
            resolve(Repository::class)->put(HaltCommand::KEY, Carbon::now());
        }
    },

    'down' => function (Builder $schema): void {
        $schema->getConnection()->table('settings')->where('key', 'flarum-realtime.app-secret')->delete();
    },
];
