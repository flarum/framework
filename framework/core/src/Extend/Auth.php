<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extend;

use Flarum\Extension\Extension;
use Flarum\Foundation\ContainerUtil;
use Illuminate\Contracts\Container\Container;

class Auth implements ExtenderInterface
{
    private array $addPasswordCheckers = [];
    private array $removePasswordCheckers = [];
    private array $addSessionTokenCheckers = [];
    private array $removeSessionTokenCheckers = [];

    /**
     * Add a new password checker.
     *
     * @param string $identifier: Unique identifier for password checker.
     * @param callable|string $callback: A closure or invokable class that contains the logic of the password checker.
     *
     * The callable should accept:
     * - $user: An instance of the User model.
     * - $password: A string.
     *
     * The callable should return:
     * - `true` if the given password is valid.
     * - `null` (or not return anything) if the given password is invalid, or this checker does not apply.
     *           Generally, `null` should be returned instead of `false` so that other
     *           password checkers can run.
     * - `false` if the given password is invalid, and no other checkers should be considered.
     *            Evaluation will be immediately halted if any checkers return `false`.
     */
    public function addPasswordChecker(string $identifier, callable|string $callback): self
    {
        $this->addPasswordCheckers[$identifier] = $callback;

        return $this;
    }

    /**
     * Remove a password checker.
     *
     * @param string $identifier: The unique identifier of the password checker to remove.
     */
    public function removePasswordChecker(string $identifier): self
    {
        $this->removePasswordCheckers[] = $identifier;

        return $this;
    }

    /**
     * Add a check that a session token has to pass on every request it signs in, for
     * example with an external identity provider. It covers the forum, admin and API.
     *
     * @param string $identifier: Unique identifier for session token checker.
     * @param callable|string $callback: A closure or invokable class that contains the logic of the session token checker.
     *
     * The callable should accept:
     * - $token: An instance of the AccessToken model. Its `user` is the user to be signed in;
     *           the request's actor is still a guest.
     * - $request: An instance of \Psr\Http\Message\ServerRequestInterface.
     *
     * The callable should return:
     * - `true` if the session may continue. Every checker has to return `true`.
     * - Anything else, including `null` or not returning anything, refuses the token. No other
     *   checkers run, the token is deleted and the session is reset.
     *
     * It is not called for a token in an `Authorization` header.
     */
    public function addSessionTokenChecker(string $identifier, callable|string $callback): self
    {
        $this->addSessionTokenCheckers[$identifier] = $callback;

        return $this;
    }

    /**
     * Remove a session token checker.
     *
     * @param string $identifier: The unique identifier of the session token checker to remove.
     */
    public function removeSessionTokenChecker(string $identifier): self
    {
        $this->removeSessionTokenCheckers[] = $identifier;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend('flarum.user.password_checkers', function ($passwordCheckers) use ($container) {
            foreach ($this->removePasswordCheckers as $identifier) {
                if (array_key_exists($identifier, $passwordCheckers)) {
                    unset($passwordCheckers[$identifier]);
                }
            }

            foreach ($this->addPasswordCheckers as $identifier => $checker) {
                $passwordCheckers[$identifier] = ContainerUtil::wrapCallback($checker, $container);
            }

            return $passwordCheckers;
        });

        $container->extend('flarum.http.session_token_checkers', function ($sessionTokenCheckers) use ($container) {
            foreach ($this->removeSessionTokenCheckers as $identifier) {
                unset($sessionTokenCheckers[$identifier]);
            }

            foreach ($this->addSessionTokenCheckers as $identifier => $checker) {
                $sessionTokenCheckers[$identifier] = ContainerUtil::wrapCallback($checker, $container);
            }

            return $sessionTokenCheckers;
        });
    }
}
