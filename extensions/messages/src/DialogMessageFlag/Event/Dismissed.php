<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\DialogMessageFlag\Event;

use Flarum\User\User;
use Illuminate\Queue\SerializesModels;

/**
 * A message's reports are gone, dismissed by a moderator. Not raised when they
 * go with the message, deleted for good.
 */
class Dismissed
{
    use SerializesModels;

    public function __construct(
        public int $messageId,
        public ?int $dialogId,
        public ?int $authorId,
        public int $count,
        public User $actor
    ) {
    }
}
