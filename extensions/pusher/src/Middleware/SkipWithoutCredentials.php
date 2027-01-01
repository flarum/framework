<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Pusher\Middleware;

use Closure;
use Flarum\Pusher\Credentials;
use Flarum\Pusher\PushJob;

class SkipWithoutCredentials
{
    public function __construct(
        protected Credentials $credentials
    ) {
    }

    public function handle(PushJob $job, Closure $next): void
    {
        if ($this->credentials->areSaved()) {
            $next($job);
        }
    }
}
