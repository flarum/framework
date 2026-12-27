<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

// For NotificationRepository::latestPerSubject(): a user's notifications newest
// first, and whether a newer one exists about the same subject. The trailing id is
// implicit on InnoDB and SQLite; PostgreSQL needs it to answer from the index.
return [
    'up' => function (Builder $schema): void {
        $schema->table('notifications', function (Blueprint $table): void {
            $table->index(['user_id', 'created_at', 'id']);
            $table->index(['user_id', 'type', 'subject_id', 'id']);
        });
    },

    'down' => function (Builder $schema): void {
        $schema->table('notifications', function (Blueprint $table): void {
            $table->dropIndex(['user_id', 'created_at', 'id']);
            $table->dropIndex(['user_id', 'type', 'subject_id', 'id']);
        });
    }
];
