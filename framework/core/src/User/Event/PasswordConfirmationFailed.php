<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User\Event;

use Flarum\User\User;

/**
 * A signed-in user gave a wrong password, or none, to confirm an action.
 *
 * Not dispatched for attempts refused with a 429, whose password isn't checked.
 */
class PasswordConfirmationFailed
{
    public function __construct(
        public User $user
    ) {
    }
}
