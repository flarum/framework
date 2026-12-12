<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Database\Migration;
use Flarum\Extension\Condition;
use Flarum\Group\Group;

// Viewing reports, dialog.viewFlags, is left to admins until it is granted.
return Migration::addPermissions([
    'dialog.flagMessages' => Group::MEMBER_ID,
], Condition::extensionEnabled('flarum-flags'));
