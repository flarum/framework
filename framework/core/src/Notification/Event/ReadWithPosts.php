<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Notification\Event;

use DateTime;
use Flarum\User\User;

/**
 * Dispatched when a user's notifications are read because they read the posts
 * they are about, or marked discussions as read. Not for one read as it is
 * delivered, because its post was read while it waited in the queue.
 */
class ReadWithPosts
{
    public function __construct(
        public User $actor,
        /** @var int[] */
        public array $notificationIds,
        public DateTime $timestamp
    ) {
    }
}
