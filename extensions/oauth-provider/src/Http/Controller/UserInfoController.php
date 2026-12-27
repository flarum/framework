<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Http\Controller;

use Flarum\OAuthProvider\Models\AccessToken;
use Flarum\OAuthProvider\ResourceServer\TokenUsage;
use Flarum\OAuthProvider\Server\AuthorizationServerFactory;
use Flarum\User\UserRepository;
use Laminas\Diactoros\Response\JsonResponse;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;

class UserInfoController implements RequestHandlerInterface
{
    public function __construct(
        protected AuthorizationServerFactory $factory,
        protected UserRepository $users,
        protected TokenUsage $usage,
    ) {
    }

    public function handle(Request $request): ResponseInterface
    {
        $resourceServer = $this->factory->resourceServer();

        try {
            $request = $resourceServer->validateAuthenticatedRequest($request);

            /** @var AccessToken|null $token */
            $token = AccessToken::query()->find($request->getAttribute('oauth_access_token_id'));

            // UserInfo is part of OpenID Connect: tokens issued for another
            // resource (RFC 8707) are not meant for it.
            if ($token?->resource !== null) {
                throw OAuthServerException::accessDenied('This access token is bound to another resource.');
            }
        } catch (OAuthServerException $exception) {
            return $exception->generateHttpResponse(new \Laminas\Diactoros\Response());
        }

        // A site that signs members in fetches their profile here: that's a use.
        if ($token !== null) {
            $this->usage->record($token, $request->getAttribute('ipAddress'));
        }

        $userId = (int) $request->getAttribute('oauth_user_id');
        $scopes = (array) $request->getAttribute('oauth_scopes', []);

        // OpenID Connect Core §5.3: UserInfo answers OpenID Connect tokens only.
        if (! in_array('openid', $scopes, true)) {
            return new JsonResponse(
                ['error' => 'insufficient_scope', 'error_description' => 'The access token does not have the openid scope.'],
                403,
                ['WWW-Authenticate' => 'Bearer error="insufficient_scope", scope="openid"'],
            );
        }

        $user = $this->users->findOrFail($userId);

        $payload = [
            'sub' => (string) $user->id,
        ];

        if (in_array('profile', $scopes, true)) {
            $payload['name'] = $user->display_name;
            $payload['preferred_username'] = $user->username;
            $payload['picture'] = $user->avatar_url;

            // Non-standard extension: srcset string for HiDPI variants when the
            // avatar driver provides them (e.g. uploaded avatars expose @2x/@3x).
            // Format: "url 1x, url@2x 2x, url@3x 3x" — same as <img srcset>.
            $srcset = $user->avatar_srcset;
            if (! empty($srcset)) {
                $payload['picture_srcset'] = $srcset;
            }
        }

        if (in_array('email', $scopes, true)) {
            $payload['email'] = $user->email;
            $payload['email_verified'] = (bool) $user->is_email_confirmed;
        }

        return new JsonResponse($payload);
    }
}
