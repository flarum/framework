<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Controller;

use Flarum\Api\Client;
use Flarum\Http\RememberAccessToken;
use Flarum\Http\Rememberer;
use Flarum\Http\SessionAuthenticator;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;

class RegisterController implements RequestHandlerInterface
{
    public function __construct(
        protected Client $api,
        protected SessionAuthenticator $authenticator,
        protected Rememberer $rememberer
    ) {
    }

    public function handle(Request $request): ResponseInterface
    {
        $attributes = $request->getParsedBody() ?? [];
        $params = ['data' => ['type' => 'users', 'attributes' => $attributes]];

        // Signing up uses the registration token up.
        $registration = is_string($attributes['token'] ?? null)
            ? RegistrationToken::query()->find($attributes['token'])
            : null;

        $response = $this->api->withParentRequest($request)->withBody($params)->post('/users');

        $body = json_decode($response->getBody(), associative: false);

        if (isset($body->data) && $token = $this->issueToken((int) $body->data->id, $registration)) {
            $session = $request->getAttribute('session');
            $this->authenticator->logIn($session, $token);

            $response = $this->rememberer->remember($response, $token);
        }

        return $response;
    }

    /**
     * The owner of the address can claim the account through an OAuth login as
     * soon as it's saved, while the rest of the sign-up (such as sending the
     * activation email) still runs. The registrant then isn't logged in.
     *
     * Private so that an existing subclass can't replace it by accident.
     */
    private function issueToken(int $userId, #[\SensitiveParameter] ?RegistrationToken $registration): ?RememberAccessToken
    {
        $user = new User;
        $user->id = $userId;

        return $user->withCredentialsLock(function (?User $user) use ($registration): ?RememberAccessToken {
            // A claim confirms the account, and leaves it with the owner's login provider only.
            $isTheirs = match (true) {
                ! $user => false,
                ! $user->is_email_confirmed => true,
                $registration?->provider && $registration->identifier => $user->loginProviders()
                    ->where($registration->only('provider', 'identifier'))
                    ->exists(),
                default => ! $user->loginProviders()->exists(),
            };

            return $isTheirs ? RememberAccessToken::generate($user->id) : null;
        });
    }
}
