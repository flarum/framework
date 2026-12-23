<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable(
    'users_tags',
    function (Blueprint $table): void {
        $table->integer('user_id')->unsigned();
        $table->integer('tag_id')->unsigned();
        $table->dateTime('read_time')->nullable();
        $table->boolean('is_hidden')->default(0);
        $table->primary(['user_id', 'tag_id']);
    }
);
