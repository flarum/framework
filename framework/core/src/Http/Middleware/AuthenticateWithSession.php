<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http\Middleware;

use Flarum\Http\AccessToken;
use Flarum\Http\RequestUtil;
use Flarum\User\Guest;
use Illuminate\Contracts\Session\Session;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface as Handler;

class AuthenticateWithSession implements Middleware
{
    public function process(Request $request, Handler $handler): Response
    {
        $session = $request->getAttribute('session');

        $token = $this->getToken($session, $request);

        $request = RequestUtil::withActor($request, $token->user ?? new Guest, $token);

        return $handler->handle($request);
    }

    private function getToken(Session $session, Request $request): ?AccessToken
    {
        if ($session->has('access_token')) {
            $token = AccessToken::findValid($session->get('access_token'));

            if ($token && ! $this->acceptsToken($token, $request)) {
                // Deleted so that a remember cookie cannot sign the session straight back in.
                $token->delete();
                $token = null;
            }

            if ($token) {
                $actor = $token->user;
                $actor->updateLastSeen();

                // Only save if last_seen_at was actually updated (throttled to 180 seconds)
                if ($actor->isDirty()) {
                    $actor->save();
                }

                $token->touch(request: $request);

                return $token;
            }

            // If this session used to have a token which is no longer valid we properly refresh the session
            $session->invalidate();
            $session->regenerateToken();
        }

        return null;
    }

    /**
     * Whether a valid session token may still authenticate this request: every checker
     * added with {@see \Flarum\Extend\Auth::addSessionTokenChecker()} has to return `true`.
     * Use that extender to add a check, for example with an identity provider. An
     * override keeps those checks by calling this method.
     *
     * Returning `false` deletes the token and resets the session. The request continues as
     * a guest, but if it needs a CSRF token it fails with a CSRF error, because the reset
     * session has a new one. It is not called for a token in an `Authorization` header.
     */
    protected function acceptsToken(AccessToken $token, Request $request): bool
    {
        foreach (resolve('flarum.http.session_token_checkers') as $checker) {
            if ($checker($token, $request) !== true) {
                return false;
            }
        }

        return true;
    }
}
