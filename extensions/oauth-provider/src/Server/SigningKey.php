<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Server;

use League\OAuth2\Server\CryptKey;

/**
 * A private key that signs tokens, with the ID (`kid`) its public key has in
 * the JWKS, so verifiers know which key to check a token against.
 */
class SigningKey extends CryptKey
{
    public function __construct(string $privateKey, public readonly string $id)
    {
        parent::__construct($privateKey, null, false);
    }
}
