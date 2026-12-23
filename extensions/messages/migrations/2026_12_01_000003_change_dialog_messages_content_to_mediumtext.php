<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

// A message within the 63,000-character limit can exceed TEXT's 65,535 bytes,
// as core found for posts.content: multibyte text, and the formatted XML's
// markup. PostgreSQL's and SQLite's text has no such limit, and SQLite would
// rebuild the whole table to change it.
return [
    'up' => function (Builder $schema): void {
        if (in_array($schema->getConnection()->getDriverName(), ['mysql', 'mariadb'])) {
            $schema->table('dialog_messages', function (Blueprint $table): void {
                $table->mediumText('content')->change();
            });
        }
    },

    // Narrowing the column would truncate longer messages, and on purge the
    // table is dropped next anyway.
    'down' => function (Builder $schema): void {
    },
];
