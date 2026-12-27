<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http\Middleware;

use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface as Handler;

class ParseJsonBody implements Middleware
{
    public function process(Request $request, Handler $handler): Response
    {
        $mediaType = Str::before($request->getHeaderLine('content-type'), ';');
        $declaredJson = Str::contains($mediaType, 'json', ignoreCase: true);

        // An undeclared JSON body is parsed too: API resources fall back to
        // decoding the raw body, so it must not look empty to the throttlers.
        if ($declaredJson || ! $request->getParsedBody()) {
            $body = $request->getBody();
            $input = json_decode((string) $body, true);

            // A controller may want to read such a body itself.
            if (! $declaredJson && $body->isSeekable()) {
                $body->rewind();
            }

            $request = $request->withParsedBody(is_array($input) ? $input : []);
        }

        return $handler->handle($request);
    }
}
