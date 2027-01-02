<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api;

use Flarum\Http\RequestUtil;
use Illuminate\Cache\RateLimiter;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Dry runs skip the write throttlers, so they are limited here: per user, or per IP address for guests.
 */
class PrecognitionThrottler
{
    public static int $maxAttempts = 60;

    public static int $decaySeconds = 60;

    public function __construct(
        protected RateLimiter $limiter
    ) {
    }

    public function __invoke(Request $request): bool
    {
        $actor = RequestUtil::getActor($request);

        $key = 'flarum.api.precognition_throttle.'.($actor->isGuest()
            ? 'ip.'.sha1((string) $request->getAttribute('ipAddress'))
            : 'user.'.$actor->id);

        return $this->limiter->hit($key, static::$decaySeconds) > static::$maxAttempts;
    }
}
