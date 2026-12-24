<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Middleware;

use Flarum\User\Throttler\PasswordResetThrottler;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * Counts password reset requests after the handler accepts them, whichever
 * controller handles the route: one it rejects (such as a failed CAPTCHA)
 * sends no email.
 */
class RecordPasswordResetRequests implements Middleware
{
    public function __construct(
        protected PasswordResetThrottler $throttler
    ) {
    }

    public function process(Request $request, Handler $handler): Response
    {
        $response = $handler->handle($request);

        if ($request->getAttribute('routeName') === 'forgot'
            && ! $request->getAttribute('bypassThrottling')
            && $response->getStatusCode() < 400) {
            $this->throttler->recordRequest($request);
        }

        return $response;
    }
}
