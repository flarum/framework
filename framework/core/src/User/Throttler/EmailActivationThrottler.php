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
use Illuminate\Support\Str;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Unactivated users can request a confirmation email,
 * this throttler applies a timeout of 5 minutes between confirmation requests.
 *
 * Requests are counted per address, so that asking to change to another one
 * doesn't hold back the activation email.
 */
class EmailActivationThrottler
{
    public static int $timeout = 300;

    public function __construct(
        protected RateLimiter $limiter
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ?bool
    {
        if ($request->getAttribute('routeName') !== 'users.confirmation.send') {
            return null;
        }

        $actor = RequestUtil::getActor($request);

        if ($this->limiter->tooManyAttempts($this->key((int) $actor->id, (string) $actor->email), 1)) {
            return true;
        }

        return null;
    }

    public function recordRequest(EmailToken $token): void
    {
        $key = $this->key($token->user_id, $token->email);

        // A hit alone doesn't extend a wait that has already started.
        $this->limiter->clear($key);
        $this->limiter->hit($key, static::$timeout);
    }

    protected function key(int $userId, string $email): string
    {
        return 'email-activation:'.sha1($userId.'|'.Str::lower($email));
    }
}
