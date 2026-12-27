<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Queue;

use Carbon\Carbon;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\Job;
use Throwable;

/**
 * Records until when a queue worker is known to be running, however it was
 * started (the scheduler, a process manager, queue:listen), so the admin
 * panel can tell a stopped queue from a busy one.
 */
class WorkerHeartbeat
{
    public const CACHE_KEY = 'flarum:queue:worker_active_until';

    /**
     * How long a worker counts as running after it last asked for a job.
     * A looping worker asks every few seconds; one started by the scheduler
     * at most a minute later.
     */
    protected const GRACE = 180;

    /**
     * A process only rewrites the record to push it at least this much later.
     */
    protected const MIN_EXTENSION = 60;

    protected int $writtenUntil = 0;

    protected ?int $workerTimeout = null;

    public function __construct(
        protected Repository $cache,
        protected SettingsRepositoryInterface $settings
    ) {
    }

    public function popping(): void
    {
        $this->extendTo(Carbon::now()->getTimestamp() + static::GRACE);
    }

    /**
     * A running job doesn't ask for another one, so the worker stays busy for
     * as long as the job may run.
     */
    public function workerTimeout(int $seconds): void
    {
        $this->workerTimeout = $seconds;
    }

    public function processing(Job $job): void
    {
        // queue:work --once starts no daemon and reports no worker options.
        $timeout = $job->timeout() ?? $this->workerTimeout ?? (int) ($this->settings->get('database-queue.timeout') ?: 60);

        $this->extendTo(Carbon::now()->getTimestamp() + $timeout + static::GRACE);
    }

    public function isActive(): bool
    {
        return (int) $this->cache->get(static::CACHE_KEY, 0) >= Carbon::now()->getTimestamp();
    }

    protected function extendTo(int $until): void
    {
        if ($until - $this->writtenUntil < static::MIN_EXTENSION) {
            return;
        }

        // Monitoring must never stop a worker, e.g. when the cache store refuses writes.
        try {
            // Another worker may be busy with a longer job.
            $until = max($until, (int) $this->cache->get(static::CACHE_KEY, 0));

            $this->cache->forever(static::CACHE_KEY, $until);
            $this->writtenUntil = $until;
        } catch (Throwable) {
        }
    }
}
