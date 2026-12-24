<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema): void {
        // Delete rows with non-existent entities so that we will be able to create
        // foreign keys without any issues.
        $schema->getConnection()
            ->table('flags')
            ->whereNotExists(function ($query): void {
                $query->selectRaw(1)->from('posts')->whereColumn('id', 'post_id');
            })
            ->delete();

        $schema->getConnection()
            ->table('flags')
            ->whereNotExists(function ($query): void {
                $query->selectRaw(1)->from('users')->whereColumn('id', 'user_id');
            })
            ->update(['user_id' => null]);

        $schema->table('flags', function (Blueprint $table): void {
            $table->foreign('post_id')->references('id')->on('posts')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
        });
    },

    'down' => function (Builder $schema): void {
        $schema->table('flags', function (Blueprint $table): void {
            $table->dropForeign(['post_id']);
            $table->dropForeign(['user_id']);
        });
    }
];
