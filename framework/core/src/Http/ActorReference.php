<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http;

use Flarum\User\User;

class ActorReference
{
    private User $actor;

    private ?AccessToken $accessToken = null;

    /**
     * Swapping the actor drops the token unless one is given; a token given must
     * be the one the actor authenticated with.
     */
    public function setActor(User $actor, ?AccessToken $accessToken = null): void
    {
        $this->actor = $actor;
        $this->accessToken = $accessToken;
    }

    public function getAccessToken(): ?AccessToken
    {
        return $this->accessToken;
    }

    public function getActor(): User
    {
        return $this->actor;
    }
}
