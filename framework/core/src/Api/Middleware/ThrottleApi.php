<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Middleware;

use Flarum\Api\Precognition;
use Flarum\Post\Exception\FloodingException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface as Handler;

class ThrottleApi implements Middleware
{
    public function __construct(
        protected array $throttlers
    ) {
    }

    public function process(Request $request, Handler $handler): Response
    {
        if ($this->throttle($request)) {
            throw new FloodingException;
        }

        return $handler->handle($request);
    }

    public function throttle(Request $request): bool
    {
        if (Precognition::active($request)) {
            if ($request->getAttribute('bypassThrottling')) {
                return false;
            }

            // Dry runs skip the throttlers for writes, but must not be unlimited.
            return resolve('flarum.api.precognition_throttler')($request) === true;
        }

        $throttle = false;
        foreach ($this->throttlers as $throttler) {
            $result = $throttler($request);

            // Explicitly returning false overrides all throttling.
            // Explicitly returning true marks the request to be throttled.
            // Anything else is ignored.
            if ($result === false) {
                return false;
            }

            if ($result === true) {
                $throttle = true;
            }
        }

        return $throttle;
    }
}
