<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

// `no action` made it impossible to delete a user who had processed an erasure.
return [
    'up' => function (Builder $schema): void {
        $connection = $schema->getConnection();

        // IDs of users who no longer exist would prevent the key from being created.
        $connection->table('gdpr_erasure')
            ->whereNotNull('processed_by')
            ->whereNotIn('processed_by', $connection->table('users')->select('id'))
            ->update(['processed_by' => null]);

        // Already gone if an earlier run was interrupted: MySQL and MariaDB drop and create it separately.
        $hasKey = in_array(['processed_by'], array_column($schema->getForeignKeys('gdpr_erasure'), 'columns'), true);

        $schema->table('gdpr_erasure', function (Blueprint $table) use ($hasKey): void {
            if ($hasKey) {
                $table->dropForeign(['processed_by']);
            }

            $table->foreign('processed_by')->references('id')->on('users')->nullOnDelete();
        });
    },
    'down' => function (Builder $schema): void {
        $schema->table('gdpr_erasure', function (Blueprint $table): void {
            $table->dropForeign(['processed_by']);
            $table->foreign('processed_by')->references('id')->on('users')->onDelete('no action');
        });
    },
];
