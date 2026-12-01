<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Command;

use Flarum\User\User;

class RemoveDialogMembers
{
    /**
     * @param array $data The request's attributes: `users` and `groups`, each a list of {id}.
     */
    public function __construct(
        public int $dialogId,
        public User $actor,
        public array $data
    ) {
    }
}
