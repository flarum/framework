<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Tests\integration\forum;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Http\UrlGenerator;
use Flarum\OAuthProvider\Extend\Resource;
use Flarum\OAuthProvider\Extend\Scope;
use Flarum\OAuthProvider\KeyManager;
use Flarum\OAuthProvider\ResourceServer\TokenValidator;
use Flarum\OAuthProvider\Testing\InteractsWithOAuth;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class KeyRotationTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use InteractsWithOAuth;

    protected const string RESOURCE = 'http://localhost/mcp';

    public function setUp(): void
    {
        parent::setUp();

        $this->extend(
            (new Extend\Csrf())
                ->exemptRoute('login')
                ->exemptRoute('oauthProvider.authorize')
                ->exemptRoute('oauthProvider.authorize.post'),
            new Scope('mcp:read', 'Read the forum'),
            new Resource(fn (UrlGenerator $url): string => $url->to('forum')->base().'/mcp', ['mcp:read']),
        );

        $this->extension('flarum-oauth-provider');

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            'oauth_provider_clients' => [$this->clientRow('public-client', false)],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function tokens(array $query = []): array
    {
        return $this->publicClientTokens('public-client', ['scope' => 'openid mcp:read', 'resource' => self::RESOURCE, ...$query]);
    }

    protected function keys(): KeyManager
    {
        return $this->app()->getContainer()->make(KeyManager::class);
    }

    protected function rotate(bool $revokeReplaced = false): void
    {
        $this->keys()->rotate($revokeReplaced);
    }

    protected function validates(string $jwt): bool
    {
        return $this->app()->getContainer()->make(TokenValidator::class)->validate($jwt, self::RESOURCE) !== null;
    }

    /**
     * @return list<string>
     */
    protected function publishedKeyIds(): array
    {
        return array_column($this->oauthJson($this->send($this->request('GET', '/.well-known/jwks.json')))['keys'], 'kid');
    }

    protected function keyId(string $jwt): ?string
    {
        return json_decode(base64_decode(strtr(explode('.', $jwt)[0], '-_', '+/')), true)['kid'] ?? null;
    }

    /**
     * The token as issued before tokens named their key.
     */
    protected function withoutKeyId(string $jwt): string
    {
        $encode = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        $signed = $encode((string) json_encode(['typ' => 'JWT', 'alg' => 'RS256'])).'.'.explode('.', $jwt)[1];

        openssl_sign($signed, $signature, $this->keys()->signingKey()->getKeyContents(), OPENSSL_ALGO_SHA256);

        return $signed.'.'.$encode($signature);
    }

    #[Test]
    public function tokens_issued_before_a_rotation_stay_valid(): void
    {
        $before = $this->tokens();
        $code = $this->publicClientCode('public-client');

        $this->rotate();

        $this->assertTrue($this->validates($before['access_token']), 'The access token still validates');

        $refreshed = $this->refresh('public-client', $before['refresh_token']);
        $this->assertSame(200, $refreshed->getStatusCode(), (string) $refreshed->getBody());

        $exchanged = $this->exchangeCode('public-client', $code);
        $this->assertSame(200, $exchanged->getStatusCode(), (string) $exchanged->getBody());

        $published = $this->publishedKeyIds();
        $this->assertCount(2, $published, 'The JWKS publishes the new key and the one it replaced');
        $this->assertSame($published[0], $this->keyId($this->oauthJson($refreshed)['access_token']), 'New tokens are signed with the new key');
        $this->assertSame($published[1], $this->keyId($before['access_token']));
    }

    #[Test]
    public function the_userinfo_endpoint_accepts_tokens_signed_with_the_replaced_key(): void
    {
        $tokens = $this->publicClientTokens('public-client');

        $this->rotate();

        $response = $this->send($this->request('GET', '/oauth/userinfo')->withHeader('Authorization', 'Bearer '.$tokens['access_token']));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_refresh_token_encrypted_with_the_replaced_key_can_be_revoked(): void
    {
        $before = $this->tokens();

        $this->rotate();

        $revoked = $this->send($this->request('POST', '/oauth/revoke', ['json' => ['token' => $before['refresh_token'], 'client_id' => 'public-client']]));
        $this->assertSame(200, $revoked->getStatusCode());
        $this->assertNotSame(200, $this->refresh('public-client', $before['refresh_token'])->getStatusCode(), 'The refresh token is revoked');
    }

    #[Test]
    public function a_replaced_signing_key_keeps_only_its_public_half(): void
    {
        $this->tokens();

        $this->rotate();

        $replaced = $this->database()->table(KeyManager::TABLE)->where('type', KeyManager::SIGNING)->whereNull('in_use')->value('key');
        $this->assertStringContainsString('PUBLIC KEY', $replaced);
        $this->assertStringNotContainsString('PRIVATE KEY', $replaced);
    }

    #[Test]
    public function revoking_the_replaced_keys_invalidates_what_they_issued(): void
    {
        $before = $this->tokens();

        $this->rotate(revokeReplaced: true);

        $this->assertFalse($this->validates($before['access_token']));
        $this->assertNotSame(200, $this->refresh('public-client', $before['refresh_token'])->getStatusCode());
        $this->assertCount(1, $this->publishedKeyIds());
    }

    #[Test]
    public function tokens_that_name_no_key_stay_valid_after_a_rotation(): void
    {
        $bound = $this->withoutKeyId($this->tokens()['access_token']);
        $unbound = $this->withoutKeyId($this->publicClientTokens('public-client')['access_token']);
        $this->assertNull($this->keyId($bound));

        $this->rotate();

        $this->assertTrue($this->validates($bound));

        $response = $this->send($this->request('GET', '/oauth/userinfo')->withHeader('Authorization', 'Bearer '.$unbound));
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_validator_that_outlives_a_request_sees_revoked_keys(): void
    {
        $before = $this->tokens();
        $validator = $this->app()->getContainer()->make(TokenValidator::class);
        $this->assertNotNull($validator->validate($before['access_token'], self::RESOURCE));

        $this->rotate(revokeReplaced: true);

        $this->assertNull($validator->validate($before['access_token'], self::RESOURCE));
    }

    #[Test]
    public function a_replaced_signing_key_is_published_until_what_it_signed_has_expired(): void
    {
        Carbon::setTestNow('2027-01-31 12:00:00');
        $this->rotate();

        // Access and ID tokens last an hour.
        Carbon::setTestNow('2027-01-31 13:59:00');
        $this->assertCount(2, $this->publishedKeyIds());

        Carbon::setTestNow('2027-01-31 14:01:00');
        $this->assertCount(1, $this->publishedKeyIds());
    }

    #[Test]
    public function a_replaced_encryption_key_is_kept_until_what_it_encrypted_has_expired(): void
    {
        Carbon::setTestNow('2027-01-31 12:00:00');
        $this->rotate();

        // A refresh token issued just before lasts a month: from January 31, until March 3.
        Carbon::setTestNow('2027-03-03 12:00:00');
        $this->assertCount(2, $this->keys()->decryptionKeys());

        Carbon::setTestNow('2027-03-05 12:00:00');
        $this->assertCount(1, $this->keys()->decryptionKeys());
    }
}
