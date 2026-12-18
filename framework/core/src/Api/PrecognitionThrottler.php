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

class PrecognitionThrottler
{
    public function __construct(
        protected RateLimiter $limiter,
        protected int $limit = 60,
        protected int $window = 60
    ) {
    }

    /**
     * @return bool whether the request must be throttled
     */
    public function __invoke(Request $request): bool
    {
        $actor = RequestUtil::getActor($request);

        $key = 'flarum.api.precognition_throttle.'.($actor->isGuest()
            ? 'ip.'.sha1((string) $request->getAttribute('ipAddress'))
            : 'user.'.$actor->id);

        return $this->limiter->hit($key, $this->window) > $this->limit;
    }
}
