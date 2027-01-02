<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\fixtures;

use Flarum\Extend;
use Flarum\User\User;

/**
 * Stands in for a concurrent request that replaces a user's password, such as an
 * OAuth login that claims an unconfirmed account.
 */
trait ReplacesPassword
{
    protected function replacePassword(int $userId): void
    {
        User::query()->whereKey($userId)->update(['password' => 'replaced']);
    }

    protected function replacePasswordWhileItIsChecked(int $userId): void
    {
        $this->extend(
            (new Extend\Auth)->addPasswordChecker('replaced-meanwhile', function () use ($userId) {
                $this->replacePassword($userId);

                return null;
            })
        );
    }
}
