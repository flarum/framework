<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User\Event;

use Flarum\User\User;

class EmailChanged
{
    // The address at the time of the change, before any later saves or changes.
    public readonly ?string $newEmail;

    public function __construct(
        public User $user,
        public ?User $actor = null,
        public readonly ?string $oldEmail = null
    ) {
        $this->newEmail = $user->email;
    }
}
