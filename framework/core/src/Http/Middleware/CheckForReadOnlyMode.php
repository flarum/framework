<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http\Middleware;

use Flarum\Foundation\ReadOnlyMode;
use Flarum\Http\Exception\ReadOnlyModeException;
use Flarum\Http\RequestUtil;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Trusts GET, HEAD and OPTIONS not to change anything, as HTTP has them.
 */
readonly class CheckForReadOnlyMode implements MiddlewareInterface
{
    protected const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(
        private ReadOnlyMode $readOnly,
        private string $frontend,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (in_array(strtoupper($request->getMethod()), self::SAFE_METHODS, true)) {
            return $handler->handle($request);
        }

        $actor = RequestUtil::getActor($request);

        if ($this->readOnly->appliesTo($actor) && ! $this->readOnly->allowsRequest($this->frontend, $request, $actor)) {
            throw new ReadOnlyModeException('The forum is currently read only.');
        }

        return $handler->handle($request);
    }
}
