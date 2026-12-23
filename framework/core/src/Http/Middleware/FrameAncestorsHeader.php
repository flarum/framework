<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http\Middleware;

use Flarum\Foundation\Config;
use Illuminate\Support\Arr;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface;

class FrameAncestorsHeader implements Middleware
{
    /**
     * An origin-level CSP host-source or scheme-source, e.g. `https://www.example.com`,
     * `https://*.example.com:8443` or `https:`. Paths are refused: browsers match
     * frame-ancestors against the parent's origin, so a path would not restrict it.
     */
    protected const string SOURCE_PATTERN = '~^(?:[a-z][a-z0-9+.-]*:|(?:[a-z][a-z0-9+.-]*://)?(?:\*|(?:\*\.)?[a-z0-9-]+(?:\.[a-z0-9-]+)*)(?::(?:\d+|\*))?/?)\z~i';

    protected string|false $policy;

    /**
     * @param array<string, string|false> $routePolicies frame-ancestors source lists keyed by this frontend's route names; false sends no header.
     *                                           Ignored when the config turns the header off.
     */
    public function __construct(
        Config $config,
        protected array $routePolicies
    ) {
        $this->policy = $this->policyFromConfig(Arr::get($config, 'headers.frameAncestors', true));
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);

        if ($this->policy === false) {
            return $response;
        }

        $routeName = $request->getAttribute('routeName');
        $policy = is_string($routeName) && array_key_exists($routeName, $this->routePolicies)
            ? $this->routePolicies[$routeName]
            : $this->policy;

        if ($policy === false || $this->hasFramingPolicy($response)) {
            return $response;
        }

        return $response->withAddedHeader('Content-Security-Policy', "frame-ancestors $policy");
    }

    protected function policyFromConfig(mixed $value): string|false
    {
        if ($value === false) {
            return false;
        }

        if (is_string($value)) {
            $value = preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        }

        $sources = array_filter(
            is_array($value) ? $value : [],
            fn ($source): bool => is_string($source) && preg_match(static::SOURCE_PATTERN, $source)
        );

        return implode(' ', array_unique(["'self'", ...$sources]));
    }

    /**
     * Browsers enforce every CSP header, so ours alongside a handler's own
     * frame-ancestors would block a looser value the handler chose; and
     * frame-ancestors makes browsers ignore X-Frame-Options, so ours would
     * loosen a handler's DENY.
     */
    protected function hasFramingPolicy(ResponseInterface $response): bool
    {
        if ($response->hasHeader('X-Frame-Options')) {
            return true;
        }

        foreach ($response->getHeader('Content-Security-Policy') as $value) {
            if (preg_match('/(?:^|[;,])\s*frame-ancestors(?:\s|;|,|$)/i', $value)) {
                return true;
            }
        }

        return false;
    }
}
