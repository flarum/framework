<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Notification\Driver;

use Carbon\Carbon;

/**
 * Keeps failing emails from holding up the action that sends them for too long:
 * a mail server that doesn't answer takes a connection timeout (60 seconds) for
 * each one.
 *
 * @internal
 */
class FailingEmails
{
    protected const MAX_SECONDS = 10;

    /**
     * A long-running process tries again after this many seconds.
     */
    protected const RETRY_AFTER = 60;

    protected float $seconds = 0;

    protected ?Carbon $lastFailedAt = null;

    public function record(Carbon $startedAt): void
    {
        $now = Carbon::now();

        $this->seconds += $startedAt->diffInSeconds($now);
        $this->lastFailedAt = $now;
    }

    public function shouldGiveUp(): bool
    {
        if ($this->lastFailedAt?->diffInSeconds(Carbon::now()) > self::RETRY_AFTER) {
            $this->seconds = 0;
        }

        return $this->seconds >= self::MAX_SECONDS;
    }
}
