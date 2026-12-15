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
 * Identifiers rather than the report: realtime queues the event, and the report
 * may be dismissed before the job runs.
 */
class Created
{
    use SerializesModels;

    public function __construct(
        public int $flagId,
        public int $messageId,
        public ?int $dialogId,
        public ?int $authorId,
        public User $actor
    ) {
    }
}
