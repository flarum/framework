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
        $maxAge = ($request->getQueryParams()['v'] ?? null) === $version ? 31536000 : 300;

        $headers = [
            'Cache-Control' => 'public, max-age='.$maxAge.($maxAge === 31536000 ? ', immutable' : ''),
            // With an Expires header present, the mod_expires rules in Flarum's .htaccess leave the lifetime alone.
            'Expires' => gmdate('D, d M Y H:i:s', time() + $maxAge).' GMT',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ];

        if (($matched = $this->matchingEtag($request->getHeaderLine('If-None-Match'), $etag)) !== null) {
            // Apache skips the output filters on a 304, so send back the tag the client has.
            $headers['ETag'] = $matched;

            return new Response('php://memory', 304, $headers);
        }

        return new Response(
            $request->getMethod() === 'HEAD' ? 'php://memory' : new Stream("$sourceDir/xslt-polyfill.min.js", 'r'),
            200,
            $headers + ['Content-Type' => 'text/javascript; charset=utf-8']
        );
    }

    /**
     * @return string|null
     */
    private function matchingEtag(string $ifNoneMatch, string $etag)
    {
        if (trim($ifNoneMatch) === '*') {
            return $etag;
        }

        // Apache's mod_deflate appends -gzip to the ETag it forwards by default.
        preg_match_all('/(?:W\/)?("([^"]*?)(?:-gzip)?")/', $ifNoneMatch, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            if ($match[2] === trim($etag, '"')) {
                return $match[1];
            }
        }

        return null;
    }
}
