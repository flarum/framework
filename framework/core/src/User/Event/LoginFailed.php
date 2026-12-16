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
 * Wrong credentials were given to log in, as counted by the login throttler.
 *
 * $user is the account the identification matched, not the request's actor.
 * Neither the identification nor the password is passed on: either may be a
 * password.
 */
class LoginFailed
{
    public function __construct(
        public ?User $user,
        public ?string $ipAddress
    ) {
    }
}
