<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Controller;

use Flarum\Http\SessionAccessToken;
use Flarum\Http\SessionAuthenticator;
use Flarum\Http\UrlGenerator;
use Flarum\User\Command\ConfirmEmail;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;

class ConfirmEmailController implements RequestHandlerInterface
{
    public function __construct(
        protected Dispatcher $bus,
        protected UrlGenerator $url,
        protected SessionAuthenticator $authenticator
    ) {
    }

    public function handle(Request $request): ResponseInterface
    {
        $token = Arr::get($request->getQueryParams(), 'token');

        $session = $request->getAttribute('session');

        try {
            $user = $this->bus->dispatch(
                new ConfirmEmail($token)
            );
        } catch (ValidationException $e) {
            $session->put('errors', $e->validator->errors());

            return new RedirectResponse($this->url->to('forum')->route('confirmEmail', ['token' => $token]));
        }

        $token = SessionAccessToken::generate($user->id);
        $this->authenticator->logIn($session, $token);

        return new RedirectResponse($this->url->to('forum')->base());
    }
}
