<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * Who started each conversation: they may take people out of a group.
 */
return [
    'up' => function (Builder $schema): void {
        $schema->table('dialogs', function (Blueprint $table): void {
            $table->unsignedInteger('user_id')->nullable();
            // PostgreSQL doesn't index a foreign key, which deleting a user scans.
            $table->index('user_id');
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    },
    'down' => function (Builder $schema): void {
        $schema->table('dialogs', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropIndex(['user_id']);
            $table->dropColumn('user_id');
        });
    },
];
