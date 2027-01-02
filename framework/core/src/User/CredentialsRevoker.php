<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User;

use Flarum\Api\ApiKey;
use Flarum\User\Event\CredentialsRevoked;
use Flarum\User\Event\PasswordChanged;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Takes an account away from everyone who can sign in to it. Afterwards only
 * someone who controls its email address can get back in.
 */
class CredentialsRevoker
{
    public function __construct(
        protected Dispatcher $events
    ) {
    }

    /**
     * Call this in {@see User::withCredentialsLock()}, on the user it passes, and
     * {@see announce()} afterwards. Other changes to the user are saved too.
     */
    public function revoke(User $user): void
    {
        $user->loginProviders()->delete();
        $user->accessTokens()->delete();
        $user->emailTokens()->delete();
        $user->passwordTokens()->delete();
        ApiKey::query()->where('user_id', $user->id)->delete();

        $user->password = Str::random(40);

        if (! $user->save()) {
            throw new RuntimeException('The account could not be saved.');
        }
    }

    /**
     * @param object ...$events More events to dispatch after the revocation's own.
     */
    public function announce(User $user, ?User $actor = null, object ...$events): void
    {
        $failure = null;

        // Listeners revoke what core doesn't know of, so one that fails
        // must not keep the other events from being dispatched.
        foreach ([new CredentialsRevoked($user), new PasswordChanged($user, $actor), ...$events] as $event) {
            try {
                $this->events->dispatch($event);
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }

        if ($failure) {
            throw new RuntimeException(
                "The credentials of user $user->id were revoked, but an extension failed to handle it ({$failure->getMessage()}). "
                ."Once that is fixed, run: php flarum users:revoke-credentials $user->id --revoke",
                previous: $failure
            );
        }
    }
}
