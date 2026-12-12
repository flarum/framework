<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Dialog\Event;

use Flarum\Messages\Dialog;
use Flarum\User\User;

class MembersRemoved
{
    /**
     * @param int[] $userIds
     * @param int[] $groupIds
     */
    public function __construct(
        public Dialog $dialog,
        public User $actor,
        public array $userIds,
        public array $groupIds
    ) {
    }
}
