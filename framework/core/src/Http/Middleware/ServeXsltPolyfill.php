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

        $version = XsltPolyfill::version() ?? (string) filemtime("$sourceDir/xslt-polyfill.min.js");
        $etag = '"xslt-polyfill-'.$version.'"';

        // A page cached before an upgrade can still ask for an older version: serve it
        // the current file, but only briefly.
        parse_str($request->getUri()->getQuery(), $query);

        $cacheControl = ($query['v'] ?? null) === $version
            ? 'public, max-age=31536000, immutable'
            : 'public, max-age=300';

        $headers = [
            'Cache-Control' => $cacheControl,
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($this->etagMatches($request->getHeaderLine('If-None-Match'), $etag)) {
            return new Response('php://memory', 304, $headers);
        }

        return new Response(
            $request->getMethod() === 'HEAD' ? 'php://memory' : new Stream("$sourceDir/xslt-polyfill.min.js", 'r'),
            200,
            $headers + ['Content-Type' => 'text/javascript; charset=utf-8']
        );
    }

    private function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        if (trim($ifNoneMatch) === '*') {
            return true;
        }

        // Apache's mod_deflate appends -gzip to the ETag it forwards by default.
        preg_match_all('/(?:W\/)?"([^"]*?)(?:-gzip)?"/', $ifNoneMatch, $matches);

        return in_array(trim($etag, '"'), $matches[1], true);
    }
}
