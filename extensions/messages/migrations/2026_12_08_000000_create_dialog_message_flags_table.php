<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Database\Migration;
use Flarum\Extension\Condition;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable(
    'dialog_message_flags',
    function (Blueprint $table): void {
        $table->increments('id');
        $table->unsignedInteger('dialog_message_id');
        $table->unsignedInteger('user_id');
        $table->string('reason')->nullable();
        $table->text('reason_detail')->nullable();
        // The reported message as the reporter saw it, and with their consent
        // the messages around it: moderators never see the conversation itself.
        $table->json('snapshot');
        // So the list doesn't read every copy.
        $table->string('excerpt');
        $table->dateTime('created_at');

        $table->unique(['dialog_message_id', 'user_id']);
        $table->index('created_at');
        // Deleting a message for good, or erasing its author, resolves its reports.
        $table->foreign('dialog_message_id')->references('id')->on('dialog_messages')->cascadeOnDelete();
        $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
    },
    Condition::extensionEnabled('flarum-flags')
);
