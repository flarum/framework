<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema): void {
        $schema->table('tags', function (Blueprint $table): void {
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        $schema->table('tags', function (Blueprint $table): void {
            $table->timestamp('created_at')->nullable()->useCurrent()->change();
            $table->timestamp('updated_at')->nullable()->useCurrent()->useCurrentOnUpdate()->change();
        });

        // The default tag is seeded before this column exists. Messages tells a reinstalled
        // tag from the one its mentions referred to by when it was created.
        $schema->getConnection()->table('tags')->whereNull('created_at')->update(['created_at' => Carbon::now()]);
    },

    'down' => function (Builder $schema): void {
        $schema->table('tags', function (Blueprint $table): void {
            $table->dropColumn('created_at', 'updated_at');
        });
    }
];
