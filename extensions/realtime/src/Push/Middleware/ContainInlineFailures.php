<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Push\Middleware;

use Closure;
use Flarum\Realtime\Push\Jobs\Job;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Queue\Jobs\SyncJob;
use Psr\Log\LoggerInterface;
use Pusher\PusherException;

/**
 * On the sync queue a push runs inside the request that caused it, after what
 * the user did has been saved, so a websocket server that is down must not fail
 * that request. On a worker failures are left to the queue.
 */
class ContainInlineFailures
{
    /**
     * While set, inline pushes are skipped rather than each waiting on a server
     * that isn't there.
     */
    public const UNREACHABLE_KEY = 'flarum-realtime.unreachable';

    public const UNREACHABLE_SECONDS = 10;

    public function __construct(
        protected Repository $cache,
        protected LoggerInterface $logger
    ) {
    }

    public function handle(Job $job, Closure $next): void
    {
        if (! $job->job instanceof SyncJob) {
            $next($job);

            return;
        }

        if ($this->cache->has(self::UNREACHABLE_KEY)) {
            return;
        }

        try {
            $next($job);
        } catch (GuzzleException|PusherException $e) {
            if ($e instanceof TransferException) {
                $this->cache->put(self::UNREACHABLE_KEY, true, self::UNREACHABLE_SECONDS);
            }

            // Not the message: it can hold the signed request URL, which could be replayed.
            $this->logger->warning(sprintf('[realtime] Could not push to the websocket server (%s).', $e::class));
        }
    }
}
