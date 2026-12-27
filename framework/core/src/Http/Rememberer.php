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
    public const int NEVER_EXPIRING_COOKIE_LIFETIME = 5 * 365 * 24 * 60 * 60;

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
     * {@see cookieLifetimeFor()} decides which tokens it applies to.
     */
    protected function cookieLifetime(): ?int
    {
        if ($this->sessionConfig->cookieExpiresOnClose()) {
            return null;
        }

        return RememberAccessToken::lifetime() ?: static::NEVER_EXPIRING_COOKIE_LIFETIME;
    }

    /**
     * Applies {@see cookieLifetime()} to a token: `null` to every remember token, a
     * number only to core's own, as a subclass of {@see RememberAccessToken} uses its
     * own lifetime. Zero means never expiring and becomes the long cookie.
     */
    protected function cookieLifetimeFor(RememberAccessToken $token): ?int
    {
        $lifetime = $this->cookieLifetime();

        if ($lifetime === null) {
            return null;
        }

        if ($token::class === RememberAccessToken::class) {
            return $lifetime ?: static::NEVER_EXPIRING_COOKIE_LIFETIME;
        }

        return $token::lifetime() ?: static::NEVER_EXPIRING_COOKIE_LIFETIME;
    }

    public function forget(ResponseInterface $response): ResponseInterface
    {
        return FigResponseCookies::set(
            $response,
            $this->cookie->expire(self::COOKIE_NAME)
        );
    }
}
