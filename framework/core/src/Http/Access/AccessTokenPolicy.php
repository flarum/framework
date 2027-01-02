<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http\Access;

use Flarum\Http\AccessToken;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;

class AccessTokenPolicy extends AbstractPolicy
{
    public function revoke(User $actor, #[\SensitiveParameter] AccessToken $token): ?string
    {
        if ($token->user_id === $actor->id || $actor->can('moderateAccessTokens', $token->owner)) {
            return $this->allow();
        }

        return null;
    }
}
