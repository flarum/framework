<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User\Throttler;

use Flarum\Http\RequestUtil;
use Flarum\User\EmailToken;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Users can request an email change,
 * this throttler applies a timeout of 5 minutes between requests.
 *
 * Every email token issued to the user counts, for activation too. They are
 * counted apart from their rows, which logging out everywhere, changing the
 * password and confirming an address delete.
 */
class EmailChangeThrottler
{
    public static int $timeout = 300;

    public function __construct(
        protected RateLimiter $limiter
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ?bool
    {
        if ($request->getAttribute('routeName') !== 'users.update') {
            return null;
        }

        if (! Arr::has($request->getParsedBody(), 'data.attributes.email')) {
            return null;
        }

        $actor = RequestUtil::getActor($request);

        if ($this->limiter->tooManyAttempts($this->key((int) $actor->id), 1)) {
            return true;
        }

        return null;
    }

    public function recordRequest(EmailToken $token): void
    {
        $key = $this->key($token->user_id);

        // A hit alone doesn't extend a wait that has already started.
        $this->limiter->clear($key);
        $this->limiter->hit($key, static::$timeout);
    }

    protected function key(int $userId): string
    {
        return 'email-change:'.$userId;
    }
}
