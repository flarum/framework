<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User;

use Flarum\Post\Exception\FloodingException;
use Flarum\User\Event\PasswordConfirmationFailed;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Checks the password a signed-in user gives to confirm an action, and limits
 * wrong ones, so that someone using their session can't guess it.
 *
 * Attempts are counted for the account alone: only a request already
 * authenticated as the user, API keys included, can use them up. Logging in
 * has its own limit, the LoginThrottler, so it stays possible.
 */
class PasswordConfirmation
{
    public static int $maxAttempts = 5;

    public static int $decaySeconds = 300;

    public function __construct(
        protected RateLimiter $limiter,
        protected Repository $cache,
        protected Dispatcher $events
    ) {
    }

    /**
     * @param mixed $password As it came in the request: anything but text or a whole number is wrong.
     * @throws FloodingException after too many wrong passwords, even if this one is right, or
     *                           while another attempt for the same user is being counted.
     */
    public function check(User $user, #[\SensitiveParameter] mixed $password): bool
    {
        $key = $this->key($user);

        // Counted before the password is checked, which is slow, so that
        // requests sent at once can't all get past the limit.
        if (! $this->countAttempt($key)) {
            throw new FloodingException;
        }

        if (! (is_string($password) || is_int($password)) || ! $user->checkPassword((string) $password)) {
            $this->events->dispatch(new PasswordConfirmationFailed($user));

            return false;
        }

        $this->limiter->clear($key);

        return true;
    }

    protected function countAttempt(string $key): bool
    {
        $count = function () use ($key): bool {
            if ($this->limiter->tooManyAttempts($key, static::$maxAttempts)) {
                return false;
            }

            $this->limiter->increment($key, static::$decaySeconds);

            return true;
        };

        $store = $this->cache->getStore();

        // The default file store reads and writes a count in two steps, so
        // attempts made at once could share one. While one is being counted,
        // any other is refused.
        return $store instanceof LockProvider
            ? $store->lock("$key:lock", 10)->get($count)
            : $count();
    }

    protected function key(User $user): string
    {
        return 'password-confirmation:'.$user->id;
    }
}
