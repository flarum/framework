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
use Flarum\Realtime\Push\ServerReachability;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Queue\Jobs\SyncJob;
use Pusher\PusherException;

/**
 * On the sync queue a push runs inside the request that caused it, after what
 * the user did has been saved, so a websocket server that is down must not fail
 * that request. On a worker failures are left to the queue.
 */
class ContainInlineFailures
{
    public function __construct(
        protected ServerReachability $server
    ) {
    }

    public function handle(Job $job, Closure $next): void
    {
        if (! $job->job instanceof SyncJob) {
            $next($job);

            return;
        }

        if ($this->server->isUnreachable()) {
            return;
        }

        try {
            $next($job);
        } catch (GuzzleException|PusherException $e) {
            $this->server->report($e);
        }
    }
}
