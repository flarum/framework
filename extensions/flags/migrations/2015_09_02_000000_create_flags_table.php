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
    'flags',
    function (Blueprint $table): void {
        $table->increments('id');
        $table->integer('post_id')->unsigned();
        $table->string('type');
        $table->integer('user_id')->unsigned()->nullable();
        $table->string('reason')->nullable();
        $table->string('reason_detail')->nullable();
        $table->dateTime('time');
    }
);
