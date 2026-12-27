<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

/**
 * For conversations from before groups could be added to:
 *
 * - who started each one, from its opening message. Where that is gone, nobody
 *   is taken to have started it: the oldest message left may be anyone's.
 * - those who left a group without a recipient Group lost their row in it.
 *   They get one back, marked as left, from the notice their leaving posted,
 *   so a recipient Group they are in, brought in now, doesn't bring them back.
 */
return [
    'up' => function (Builder $schema): void {
        $db = $schema->getConnection();
        $prefix = $db->getTablePrefix();

        $db->table('dialogs')->whereNull('user_id')->whereNotNull('first_message_id')->update([
            'user_id' => $db->raw("(SELECT dm.user_id FROM {$prefix}dialog_messages dm WHERE dm.id = {$prefix}dialogs.first_message_id AND dm.number = 1)"),
        ]);

        $db->table('dialog_user')->insertUsing(
            ['dialog_id', 'user_id', 'joined_at', 'left_at', 'is_recipient'],
            $db->table('dialog_messages')
                ->selectRaw('dialog_id, user_id, MAX(created_at), MAX(created_at), false')
                ->where('type', 'userLeft')
                ->whereNotNull('user_id')
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('dialog_user')
                    ->whereColumn('dialog_user.dialog_id', 'dialog_messages.dialog_id')
                    ->whereColumn('dialog_user.user_id', 'dialog_messages.user_id'))
                ->groupBy('dialog_id', 'user_id')
        );
    },
    'down' => function (Builder $schema): void {
    },
];
