<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Pusher\Middleware;

use Closure;
use Flarum\Pusher\PushJob;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Pusher\ApiErrorException;
use Throwable;

/**
 * On the sync queue a push runs inside the request that caused it, after what
 * the user did has been saved, so it must not fail that request or make each
 * one wait on a Pusher that doesn't answer. On a worker failures are left to
 * the queue, for its retries and its list of failed jobs.
 */
class ContainInlineFailures
{
    protected const PAUSED = 'flarum-pusher.unreachable';
    protected const PAUSE_SECONDS = 30;

    public function __construct(
        protected Repository $cache,
        protected LoggerInterface $logger
    ) {
    }

    public function handle(PushJob $job, Closure $next): void
    {
        if (! $job->job instanceof SyncJob) {
            $next($job);

            return;
        }

        if ($this->cache->has(static::PAUSED)) {
            return;
        }

        try {
            $next($job);
        } catch (Throwable $e) {
            $this->report($e);
        }
    }

    protected function report(Throwable $e): void
    {
        // The SDK throws a failed GET as it is, and wraps a failed POST with status 0,
        // before 7.3 without the exception behind it.
        if ($e instanceof GuzzleException || ($e instanceof ApiErrorException && $e->getCode() === 0)) {
            $this->cache->put(static::PAUSED, true, static::PAUSE_SECONDS);

            $cause = $e instanceof GuzzleException ? $e : $e->getPrevious();
            $errno = $cause instanceof ConnectException || $cause instanceof RequestException
                ? $cause->getHandlerContext()['errno'] ?? null
                : null;

            // Never the message: it holds the signed request URL, which could be replayed.
            $this->logger->warning(sprintf(
                '[pusher] Could not reach Pusher (%s). Live updates are paused for %d seconds.',
                $errno === null ? 'no answer' : "cURL error $errno",
                static::PAUSE_SECONDS
            ));
        } elseif ($e instanceof ApiErrorException) {
            $this->logger->warning(sprintf('[pusher] Pusher rejected a live update (status %d): %s', $e->getCode(), Str::limit($e->getMessage(), 200)));
        } else {
            $this->logger->error("[pusher] Could not send a live update: $e");
        }
    }
}
