<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User\Command;

use Flarum\Foundation\DispatchEventsTrait;
use Flarum\User\EmailToken;
use Flarum\User\User;
use Flarum\User\UserRepository;
use Flarum\User\UserValidator;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

class ConfirmEmailHandler
{
    use DispatchEventsTrait;

    public function __construct(
        protected Dispatcher $events,
        protected UserRepository $users,
        protected UserValidator $validator
    ) {
    }

    /**
     * @throws ValidationException if someone else has taken the address since the token was sent
     */
    public function handle(ConfirmEmail $command): User
    {
        /** @var EmailToken $token */
        $token = EmailToken::validOrFail($command->token);

        $user = $token->user;
        $user->changeEmail($token->email);

        $user->activate();

        try {
            // Without a savepoint, PostgreSQL refuses the check below when a
            // transaction is already open.
            $user->newQuery()->withSavepointIfNeeded(fn () => $user->save());
        } catch (UniqueConstraintViolationException $e) {
            $this->validator->setUser($user);
            $this->validator->assertValid(['email' => $token->email]);

            throw $e;
        }

        $this->dispatchEventsFor($user);

        // Delete *all* tokens for the user, in case other ones were sent first
        $user->emailTokens()->delete();

        return $user;
    }
}
