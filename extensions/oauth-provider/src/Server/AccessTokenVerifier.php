<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Server;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Flarum\OAuthProvider\KeyManager;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use Psr\Clock\ClockInterface;

/**
 * Parses an access token JWT issued by this provider and checks its signature
 * plus any extra constraints. Never throws for bad input.
 */
class AccessTokenVerifier
{
    public function __construct(protected KeyManager $keys)
    {
    }

    public function verify(#[\SensitiveParameter] string $jwt, Constraint ...$constraints): ?UnencryptedToken
    {
        $token = $this->parse($jwt);
        $publicKey = $token === null ? null : $this->publicKeyFor($token);

        if ($publicKey === null) {
            return null;
        }

        $signedWith = new SignedWith(new Sha256(), InMemory::plainText($publicKey));

        return (new Validator())->validate($token, $signedWith, ...$constraints) ? $token : null;
    }

    public function parse(#[\SensitiveParameter] string $jwt): ?UnencryptedToken
    {
        if ($jwt === '') {
            return null;
        }

        try {
            $token = (new Parser(new JoseEncoder()))->parse($jwt);
        } catch (\Throwable) {
            return null;
        }

        return $token instanceof UnencryptedToken ? $token : null;
    }

    /**
     * The public key to verify the token with: the one its `kid` names or,
     * for tokens issued before tokens named their key, the one that verifies.
     */
    public function publicKeyFor(UnencryptedToken $token): ?string
    {
        // This may outlive a request (TokenValidator is a singleton): a key
        // rotated meanwhile, maybe revoked, is seen.
        $this->keys->forget();

        $kid = $token->headers()->get('kid');

        if ($kid !== null) {
            return is_string($kid) ? $this->keys->verificationKey($kid) : null;
        }

        foreach ($this->keys->verificationKeys() as $key) {
            if ((new Validator())->validate($token, new SignedWith(new Sha256(), InMemory::plainText($key['publicKey'])))) {
                return $key['publicKey'];
            }
        }

        return null;
    }

    /**
     * Carbon-backed so Carbon::setTestNow() applies.
     */
    public function clock(): ClockInterface
    {
        return new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return CarbonImmutable::now();
            }
        };
    }
}
