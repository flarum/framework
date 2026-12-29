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
     * For a token that never expires, as a max-age of zero would make a session cookie.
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
     * How long the browser should keep the remember cookie: `0` means never
     * expiring (five years), `null` makes it a session cookie.
     *
     * A number only applies to core's own token: a token subclass has its own lifetime.
     */
    protected function cookieLifetime(): ?int
    {
        if ($this->sessionConfig->cookieExpiresOnClose()) {
            return null;
        }

        return RememberAccessToken::lifetime() ?: static::NEVER_EXPIRING_COOKIE_LIFETIME;
    }

    protected function cookieLifetimeFor(RememberAccessToken $token): ?int
    {
        $lifetime = $this->cookieLifetime();

        if ($lifetime !== null && $token::class !== RememberAccessToken::class) {
            $lifetime = $token::lifetime();
        }

        return $lifetime === 0 ? static::NEVER_EXPIRING_COOKIE_LIFETIME : $lifetime;
    }

    public function forget(ResponseInterface $response): ResponseInterface
    {
        return FigResponseCookies::set(
            $response,
            $this->cookie->expire(self::COOKIE_NAME)
        );
    }
}
