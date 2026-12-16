<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Server;

use Flarum\OAuthProvider\KeyManager;
use League\OAuth2\Server\AuthorizationValidators\AuthorizationValidatorInterface;
use League\OAuth2\Server\AuthorizationValidators\BearerTokenValidator;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * league/oauth2-server's bearer token validator, given the public key that
 * signed the token rather than always the one in use.
 */
class KeyedBearerTokenValidator implements AuthorizationValidatorInterface
{
    public function __construct(
        protected AccessTokenRepositoryInterface $accessTokens,
        protected AccessTokenVerifier $verifier,
        protected KeyManager $keys,
    ) {
    }

    public function validateAuthorization(ServerRequestInterface $request): ServerRequestInterface
    {
        $jwt = trim((string) preg_replace('/^\s*Bearer\s/i', '', $request->getHeaderLine('authorization')));
        $token = $this->verifier->parse($jwt);

        // Otherwise the one in use, for league's validator to reject the token with.
        $publicKey = ($token === null ? null : $this->verifier->publicKeyFor($token))
            ?? $this->keys->verificationKeys()[0]['publicKey'];

        $validator = new BearerTokenValidator($this->accessTokens);
        $validator->setPublicKey(new CryptKey($publicKey, null, false));

        return $validator->validateAuthorization($request);
    }
}
