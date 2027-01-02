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
 * Core has revoked the password, tokens, API keys and login providers of
 * whoever could sign in to the account. Listeners should revoke any sign-in
 * credentials their extension keeps, such as second factors.
 */
class CredentialsRevoked
{
    public function __construct(
        public User $user
    ) {
    }
}
