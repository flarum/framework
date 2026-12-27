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
     * Returns `null` for a host that is not allowed, a scheme other than http(s), user
     * info, a backslash, an ASCII control character or invalid UTF-8.
     * Relative paths are rejected too; use {@see validatePath()} for those.
     *
     * @param list<string>|null $allowedHosts Overrides {@see allowedHosts()}.
     */
    public function validate(?string $url, ?array $allowedHosts = null): ?Uri
    {
        if (empty($url)) {
            return null;
        }

        if ($this->containsInvalidCharacters($url)) {
            return null;
        }

        try {
            $uri = new Uri($url);
        } catch (\InvalidArgumentException) {
            return null;
        }

        if ($uri->getUserInfo() !== '') {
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
     *
     * ASCII control characters and invalid UTF-8 are rejected too.
     */
    public function validatePath(?string $path, string $fallback = '/'): string
    {
        if (empty($path)) {
            return $fallback;
        }

        if (! str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '://')
            || $this->containsInvalidCharacters($path)
        ) {
            return $fallback;
        }

        return $path;
    }

    protected function containsInvalidCharacters(string $value): bool
    {
        return str_contains($value, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
            || ! mb_check_encoding($value, 'UTF-8');
    }
}
