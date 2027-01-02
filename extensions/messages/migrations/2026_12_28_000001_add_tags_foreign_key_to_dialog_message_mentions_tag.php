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

return [
    // Purging tags rolls this back first, so the key doesn't keep its table from being dropped.
    'dependsOn' => ['flarum-tags'],

    'up' => function (Builder $schema) use ($foreignKey): void {
        if ($foreignKey($schema)) {
            return;
        }

        // Mentions of tags deleted while the key was missing, and of tags whose id a
        // reinstalled Tags gave to a newer tag.
        $schema->getConnection()
            ->table('dialog_message_mentions_tag')
            ->whereNotExists(function ($query): void {
                $query->selectRaw(1)
                    ->from('tags')
                    ->whereColumn('tags.id', 'dialog_message_mentions_tag.mentions_tag_id')
                    ->where(function ($query): void {
                        $query->whereNull('tags.created_at')
                            ->orWhereNull('dialog_message_mentions_tag.created_at')
                            ->orWhereColumn('tags.created_at', '<=', 'dialog_message_mentions_tag.created_at');
                    });
            })
            ->delete();

        $schema->table('dialog_message_mentions_tag', function (Blueprint $table): void {
            $table->foreign('mentions_tag_id')->references('id')->on('tags')->cascadeOnDelete();
        });
    },

    'down' => function (Builder $schema) use ($foreignKey): void {
        if ($name = $foreignKey($schema)) {
            $schema->table('dialog_message_mentions_tag', function (Blueprint $table) use ($name): void {
                $table->dropForeign($name);
            });
        }
    },
];
