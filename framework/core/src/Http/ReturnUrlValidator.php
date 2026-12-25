<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http;

use Flarum\Foundation\Config;
use Laminas\Diactoros\Uri;

/**
 * Validates caller-supplied URLs before Flarum redirects a browser to them.
 */
class ReturnUrlValidator
{
    public function __construct(
        protected Config $config
    ) {
    }

    /**
     * @return list<string>
     */
    public function allowedHosts(): array
    {
        return array_values(array_merge(
            [$this->config->url()->getHost()],
            $this->config->offsetGet('redirectDomains') ?? []
        ));
    }

    /**
     * Returns `null` for a host that is not allowed or a scheme other than http(s).
     * Relative paths are rejected too; use {@see validatePath()} for those.
     *
     * @param list<string>|null $allowedHosts Overrides {@see allowedHosts()}.
     */
    public function validate(?string $url, ?array $allowedHosts = null): ?Uri
    {
        if (empty($url)) {
            return null;
        }

        try {
            $uri = new Uri($url);
        } catch (\InvalidArgumentException) {
            return null;
        }

        if (! in_array($uri->getHost(), $allowedHosts ?? $this->allowedHosts(), true)) {
            return null;
        }

        return $uri;
    }

    /**
     * Validate an absolute return URL, falling back to the forum's base URL.
     *
     * @param list<string>|null $allowedHosts Overrides {@see allowedHosts()}.
     */
    public function sanitize(?string $url, ?string $fallback = null, ?array $allowedHosts = null): Uri
    {
        return $this->validate($url, $allowedHosts)
            ?? new Uri($fallback ?? (string) $this->config->url());
    }

    /**
     * Validate a same-origin relative path, falling back to `/`.
     *
     * Backslashes are rejected because browsers read them as slashes, which turns
     * `/\host` into the protocol-relative `//host`.
     */
    public function validatePath(?string $path, string $fallback = '/'): string
    {
        if (empty($path)) {
            return $fallback;
        }

        if (! str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '://')
            || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
        ) {
            return $fallback;
        }

        return $path;
    }
}
