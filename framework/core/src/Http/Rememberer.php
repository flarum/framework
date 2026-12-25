<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http;

use Dflydev\FigCookies\FigResponseCookies;
use Psr\Http\Message\ResponseInterface;

class Rememberer
{
    public const COOKIE_NAME = 'remember';

    /**
     * For a token that never expires: a max-age of zero would make the cookie a
     * session cookie.
     */
    public const NEVER_EXPIRING_COOKIE_LIFETIME = 5 * 365 * 24 * 60 * 60;

    public function __construct(
        protected CookieFactory $cookie,
        protected SessionConfig $sessionConfig
    ) {
    }

    /**
     * Sets the remember cookie on a response.
     */
    public function remember(ResponseInterface $response, #[\SensitiveParameter] RememberAccessToken $token): ResponseInterface
    {
        return FigResponseCookies::set(
            $response,
            $this->cookie->make(self::COOKIE_NAME, $token->token, $this->cookieLifetimeFor($token))
        );
    }

    /**
     * How long the browser should keep the remember cookie, or `null` to keep
     * it only until the browser closes.
     *
     * An override's `null` applies to every remember token, its number (0 for never
     * expiring) only to core's own: a subclass of {@see RememberAccessToken} keeps
     * its own lifetime.
     */
    protected function cookieLifetime(): ?int
    {
        if ($this->sessionConfig->cookieExpiresOnClose()) {
            return null;
        }

        return RememberAccessToken::lifetime() ?: self::NEVER_EXPIRING_COOKIE_LIFETIME;
    }

    protected function cookieLifetimeFor(RememberAccessToken $token): ?int
    {
        $lifetime = $this->cookieLifetime();

        if ($lifetime === null) {
            return null;
        }

        if ($token::class === RememberAccessToken::class) {
            return $lifetime ?: self::NEVER_EXPIRING_COOKIE_LIFETIME;
        }

        return $token::lifetime() ?: self::NEVER_EXPIRING_COOKIE_LIFETIME;
    }

    public function forget(ResponseInterface $response): ResponseInterface
    {
        return FigResponseCookies::set(
            $response,
            $this->cookie->expire(self::COOKIE_NAME)
        );
    }
}
