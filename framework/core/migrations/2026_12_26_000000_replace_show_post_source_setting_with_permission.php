<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Group\Group;
use Illuminate\Database\Schema\Builder;

return [
    // The setting showed sources to everyone, guests included.
    'up' => function (Builder $schema) {
        $db = $schema->getConnection();

        if ($db->table('settings')->where('key', 'show_post_source')->value('value')) {
            $db->table('group_permission')->updateOrInsert([
                'group_id' => Group::GUEST_ID,
                'permission' => 'viewPostSource',
            ]);
        }

        $db->table('settings')->where('key', 'show_post_source')->delete();
    },

    'down' => function (Builder $schema) {
        $db = $schema->getConnection();
        $permission = $db->table('group_permission')->where('permission', 'viewPostSource');

        // The setting can't express a narrower grant, so those stay hidden.
        if ((clone $permission)->where('group_id', Group::GUEST_ID)->exists()) {
            $db->table('settings')->updateOrInsert(['key' => 'show_post_source'], ['value' => '1']);
        }

        $permission->delete();
    }
];
