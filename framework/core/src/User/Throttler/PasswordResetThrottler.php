<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User\Throttler;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Limits password reset requests from one IP address, for one email address
 * and in all.
 *
 * Nothing is counted for an email address alone, so a requester can't block
 * a reset asked for from elsewhere, or learn that one was. The emails one
 * account gets are limited by RequestPasswordResetJob, which knows the account.
 *
 * Requests are counted by the RecordPasswordResetRequests middleware.
 */
class PasswordResetThrottler
{
    /**
     * Seconds between reset requests for one email address from one IP
     * address, and between reset emails to one account.
     */
    public static int $timeout = 300;

    public static int $maxRequestsPerIp = 30;

    public static int $ipDecaySeconds = 900;

    public function __construct(
        protected RateLimiter $limiter
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ?bool
    {
        if ($request->getAttribute('routeName') !== 'forgot') {
            return null;
        }

        [$emailKey, $ipKey] = $this->keys($request);

        if ($this->limiter->tooManyAttempts($emailKey, 1)
            || $this->limiter->tooManyAttempts($ipKey, static::$maxRequestsPerIp)) {
            return true;
        }

        return null;
    }

    public function recordRequest(ServerRequestInterface $request): void
    {
        [$emailKey, $ipKey] = $this->keys($request);

        $this->limiter->hit($emailKey, static::$timeout);
        $this->limiter->hit($ipKey, static::$ipDecaySeconds);
    }

    /**
     * @return array{string, string}
     */
    protected function keys(ServerRequestInterface $request): array
    {
        $ip = (string) $request->getAttribute('ipAddress');

        $email = Arr::get((array) $request->getParsedBody(), 'email');
        $email = is_string($email) ? Str::lower(trim($email)) : '';

        return [
            'password-reset:'.sha1($ip.'|'.$email),
            'password-reset-ip:'.sha1($ip),
        ];
    }
}
