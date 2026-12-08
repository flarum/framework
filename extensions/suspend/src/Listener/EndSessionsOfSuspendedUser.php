<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Suspend\Listener;

use Carbon\Carbon;
use Flarum\Http\RememberAccessToken;
use Flarum\Http\SessionAccessToken;
use Flarum\Suspend\Event\SessionsTerminated;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * On the model rather than the Suspended event, which only API saves dispatch.
 *
 * Developer tokens are kept: they get only guest permissions while the user is
 * suspended, and a suspension is usually temporary.
 */
class EndSessionsOfSuspendedUser
{
    public function __construct(
        protected Dispatcher $events
    ) {
    }

    public function handle(User $user): void
    {
        if (! $this->becameSuspended($user)) {
            return;
        }

        $user->accessTokens()
            ->whereIn('type', [SessionAccessToken::$type, RememberAccessToken::$type])
            ->delete();

        $this->events->dispatch(new SessionsTerminated($user));
    }

    /**
     * The suspend modal sends a recomputed date on every edit, so a change of
     * date alone would log the user out again whenever a moderator fixes the
     * message of an active suspension.
     */
    protected function becameSuspended(User $user): bool
    {
        if (! $user->wasChanged('suspended_until')) {
            return false;
        }

        $now = Carbon::now();
        $until = $user->suspended_until;
        $before = $user->getOriginal('suspended_until');

        return $until !== null && $until->gt($now) && ($before === null || $before->lte($now));
    }
}
