<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages;

use Illuminate\Cache\RateLimiter;

/**
 * What a member has sent lately, for DialogMessageThrottler to hold against
 * its limits. Kept apart from the messages themselves, which can be deleted
 * along with the conversation they were in.
 */
class SendingRecord
{
    public const HOUR = 3600;

    public function __construct(
        protected RateLimiter $limiter
    ) {
    }

    public function recordMessage(int $userId): void
    {
        $this->limiter->increment($this->key('message', $userId), DialogMessageThrottler::$timeout);
    }

    public function recordNewDialog(int $userId): void
    {
        $this->limiter->increment($this->key('dialogs', $userId), self::HOUR);
    }

    public function recordReached(int $userId, int $people): void
    {
        if ($people > 0) {
            $this->limiter->increment($this->key('reached', $userId), self::HOUR, $people);
        }
    }

    /** Whether they sent something within the pause between messages. */
    public function sentJustNow(int $userId): bool
    {
        return $this->limiter->tooManyAttempts($this->key('message', $userId), 1);
    }

    public function newDialogsThisHour(int $userId): int
    {
        return (int) $this->limiter->attempts($this->key('dialogs', $userId));
    }

    public function reachedThisHour(int $userId): int
    {
        return (int) $this->limiter->attempts($this->key('reached', $userId));
    }

    protected function key(string $counter, int $userId): string
    {
        return "flarum-messages.sending.$counter:$userId";
    }
}
