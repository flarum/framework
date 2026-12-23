<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Queue\Console;

use Flarum\Settings\SettingsRepositoryInterface;

class DatabaseWorkerArgs
{
    /**
     * Seconds after which a scheduled worker stops taking new jobs, so a fresh
     * one starts on current code. Short of a whole number of minutes, so a run
     * without a long last job ends before the next tick.
     */
    public const MAX_TIME = 285;

    /**
     * Jobs may set a longer timeout of their own than the worker's; bundled
     * extensions go up to 15 minutes.
     */
    protected const LONGEST_JOB = 900;

    protected const MARGIN = 30;

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
    }

    public function args(): array
    {
        $args = [
            '--stop-when-empty',
            // --sleep defaults to 3 s, slept on an empty queue before --stop-when-empty exits.
            '--sleep' => 0,
            '--max-time' => static::MAX_TIME,
        ];

        $limits = [
            '--tries' => ['database-queue.retries', 1000],
            '--memory' => ['database-queue.memory', 1048576],
            '--rest' => ['database-queue.rest', 86400],
            '--backoff' => ['database-queue.backoff', 86400],
        ];

        foreach ($limits as $option => [$key, $max]) {
            if ($value = $this->positiveInt($key, $max)) {
                $args[$option] = $value;
            }
        }

        if ($this->settings->get('database-queue.timeout')) {
            $args['--timeout'] = $this->timeout();
        }

        return $args;
    }

    public function timeout(): int
    {
        return $this->positiveInt('database-queue.timeout', 86400) ?? 60;
    }

    protected function positiveInt(string $key, int $max): ?int
    {
        $value = (int) $this->settings->get($key);

        return $value > 0 ? min($value, $max) : null;
    }

    /**
     * Seconds before a reserved job counts as abandoned and is handed to
     * another worker, which with one try marks it failed. It covers the timeout
     * setting and bundled jobs; workers run with a longer --timeout need the
     * setting raised to match.
     */
    public function retryAfter(): int
    {
        return max($this->timeout(), static::LONGEST_JOB) + static::MARGIN;
    }

    /**
     * Minutes the scheduled worker's overlap lock lasts if its process is
     * killed before releasing it: a run plus the last job it may start.
     */
    public function lockMinutes(): int
    {
        return (int) ceil((static::MAX_TIME + $this->retryAfter()) / 60);
    }
}
