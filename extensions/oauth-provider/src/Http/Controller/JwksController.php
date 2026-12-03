<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Http\Controller;

use Flarum\OAuthProvider\KeyManager;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * JSON Web Key Set endpoint — `/.well-known/jwks.json`.
 *
 * Exposes the RSA public keys so OIDC/OAuth 2 clients can verify JWT access
 * tokens and ID tokens issued by this provider without a pre-shared key. A
 * token's `kid` header names the key that signed it.
 */
class JwksController implements RequestHandlerInterface
{
    public function __construct(protected KeyManager $keys)
    {
    }

    public function handle(Request $request): ResponseInterface
    {
        $keys = [];

        // During a rotation, the replaced key too: tokens it signed are still valid.
        foreach ($this->keys->verificationKeys() as $key) {
            $details = openssl_pkey_get_details(openssl_pkey_get_public($key['publicKey']) ?: throw new RuntimeException('Invalid public key'));

            if ($details === false || ! isset($details['rsa'])) {
                throw new RuntimeException('Failed to extract RSA key details');
            }

            $keys[] = [
                'kty' => 'RSA',
                'use' => 'sig',
                'alg' => 'RS256',
                'kid' => $key['id'],
                'n' => $this->base64UrlEncode($details['rsa']['n']),
                'e' => $this->base64UrlEncode($details['rsa']['e']),
            ];
        }

        return new JsonResponse(['keys' => $keys]);
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
