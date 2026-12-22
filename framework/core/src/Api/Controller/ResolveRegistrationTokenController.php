<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Controller;

use Flarum\Api\JsonApi;
use Flarum\Api\Resource\UserResource;
use Flarum\User\Exception\InvalidConfirmationTokenException;
use Flarum\User\RegistrationToken;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Resolves a registration token submitted in the POST body and returns the
 * non-sensitive fields needed to pre-populate the sign-up modal.
 *
 * The token is accepted in the body (not the URL) so it never appears in
 * server access logs, browser history, or Referer headers.
 *
 * Only username, email, and the names of the fields the visitor can't change
 * are returned. A username that can't be registered as it is isn't one of them.
 * Provider name, identifier, and payload internals are NOT exposed.
 *
 * No authentication is required — possession of the short-lived token is
 * proof of authorisation.
 */
class ResolveRegistrationTokenController implements RequestHandlerInterface
{
    public function __construct(
        protected JsonApi $api
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $tokenValue = Arr::get($request->getParsedBody(), 'token');

        try {
            $token = RegistrationToken::validOrFail((string) $tokenValue);
        } catch (InvalidConfirmationTokenException) {
            return new JsonResponse(['errors' => [['status' => '404', 'title' => 'Not Found']]], 404);
        }

        $provided = array_keys($token->user_attributes ?? []);

        /** @var UserResource $users */
        $users = $this->api->getResource(UserResource::class);

        if (in_array('username', $provided, true) && ! $users->canUseProvidedUsername($token->user_attributes['username'] ?? null, $request)) {
            $provided = array_values(array_diff($provided, ['username']));
        }

        return new JsonResponse([
            'username' => $token->user_attributes['username'] ?? ($token->payload['suggested']['username'] ?? null),
            'email' => $token->user_attributes['email'] ?? ($token->payload['suggested']['email'] ?? null),
            'provided' => $provided,
        ]);
    }
}
