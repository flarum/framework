<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

// SQLite reports foreign keys without a name: those are dropped by their columns.
$foreignKey = function (Builder $schema): string|array|null {
    foreach ($schema->getForeignKeys('dialog_message_mentions_tag') as $foreignKey) {
        if ($foreignKey['columns'] === ['mentions_tag_id']) {
            return $foreignKey['name'] ?? $foreignKey['columns'];
        }
    }

    return null;
};

// Forums that had tags when messages was installed got this key unrecorded, so purging
// tags couldn't remove it. The next migration adds it back, recorded as depending on tags.
return [
    'up' => function (Builder $schema) use ($foreignKey): void {
        if ($name = $foreignKey($schema)) {
            $schema->table('dialog_message_mentions_tag', function (Blueprint $table) use ($name): void {
                $table->dropForeign($name);
            });
        }
    },

    // Which forums had the key isn't recorded, so it isn't put back.
    'down' => function (): void {
    },
];
