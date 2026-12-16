<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Suspend\Event;

use Flarum\User\User;

/**
 * Dispatched after a user who has just been suspended loses their sessions,
 * whether or not they had any. The tokens go in a single query, so no model
 * events fire for them. Developer tokens are kept.
 */
class SessionsTerminated
{
    public function __construct(
        public User $user
    ) {
    }
}
