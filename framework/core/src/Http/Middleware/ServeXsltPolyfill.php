<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http\Middleware;

use Flarum\Formatter\XsltPolyfill;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Served from core so it needs no `assets:publish`, ahead of the forum pipeline so it starts no session.
 */
class ServeXsltPolyfill implements Middleware
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getUri()->getPath() !== XsltPolyfill::PATH
            || ! in_array($request->getMethod(), ['GET', 'HEAD'], true)
            || ($sourceDir = XsltPolyfill::findSource()) === null) {
            return $handler->handle($request);
        }

        $file = "$sourceDir/xslt-polyfill.min.js";
        $modified = (int) filemtime($file);

        // A page cached before an upgrade can still ask for an older version: serve it
        // the current file, but only briefly.
        $version = XsltPolyfill::version();
        $maxAge = $version !== null && ($request->getQueryParams()['v'] ?? null) === $version ? 31536000 : 300;

        // Revalidation uses Last-Modified rather than an ETag, which web servers and
        // proxies rewrite in their own ways when they compress the response.
        $headers = [
            'Cache-Control' => 'public, max-age='.$maxAge.($maxAge === 31536000 ? ', immutable' : ''),
            'Expires' => gmdate('D, d M Y H:i:s', time() + $maxAge).' GMT',
            'Last-Modified' => gmdate('D, d M Y H:i:s', $modified).' GMT',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $since = strtotime($request->getHeaderLine('If-Modified-Since'));

        if ($since !== false && $since >= $modified) {
            return new Response('php://memory', 304, $headers);
        }

        return new Response(
            $request->getMethod() === 'HEAD' ? 'php://memory' : new Stream($file, 'r'),
            200,
            $headers + ['Content-Type' => 'text/javascript; charset=utf-8']
        );
    }
}
