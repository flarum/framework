<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The update form stays at `?update` for admins without a shell. Every POST
 * passes, as the updater checks it: the extension manager's web update posts
 * to the forum root with a one-time token that stands in for the credentials.
 */
class ShowMaintenanceDuringUpdate implements Middleware
{
    public const QUERY_PARAM = 'update';

    public function __construct(
        protected RequestHandlerInterface $maintenanceHandler
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getMethod() === 'POST'
            || array_key_exists(self::QUERY_PARAM, $request->getQueryParams())) {
            return $handler->handle($request);
        }

        return $this->maintenanceHandler->handle($request);
    }
}
