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
            ->table('post_mentions_post')
            ->whereNotExists(function ($query): void {
                $query->selectRaw(1)->from('posts')->whereColumn('id', 'post_id');
            })
            ->orWhereNotExists(function ($query): void {
                $query->selectRaw(1)->from('posts')->whereColumn('id', 'mentions_post_id');
            })
            ->delete();

        $schema->table('post_mentions_post', function (Blueprint $table): void {
            $table->foreign('post_id')->references('id')->on('posts')->onDelete('cascade');
            $table->foreign('mentions_post_id')->references('id')->on('posts')->onDelete('cascade');
        });
    },

    'down' => function (Builder $schema): void {
        $schema->table('posts_mentions_posts', function (Blueprint $table): void {
            $table->dropForeign(['post_id']);
            $table->dropForeign(['mentions_post_id']);
        });
    }
];
