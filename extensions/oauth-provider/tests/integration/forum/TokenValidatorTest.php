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
use Flarum\OAuthProvider\ClientRegistration\AllowedClients;
use Flarum\OAuthProvider\Extend\Resource;
use Flarum\OAuthProvider\Extend\Scope;
use Flarum\OAuthProvider\Models\AccessToken;
use Flarum\OAuthProvider\Models\Client;
use Flarum\OAuthProvider\ResourceServer\TokenValidator;
use Flarum\OAuthProvider\Testing\InteractsWithOAuth;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class TokenValidatorTest extends TestCase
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

    protected function validator(): TokenValidator
    {
        return $this->app()->getContainer()->make(TokenValidator::class);
    }

    protected function accessToken(): string
    {
        return $this->publicClientTokens('public-client', ['scope' => 'openid mcp:read', 'resource' => self::RESOURCE])['access_token'];
    }

    #[Test]
    public function valid_token_resolves_user_client_and_scopes(): void
    {
        $jwt = $this->accessToken();

        $validated = $this->validator()->validate($jwt, self::RESOURCE);

        $this->assertNotNull($validated);
        $this->assertSame(2, $validated->user->id);
        $this->assertSame('public-client', $validated->clientId);
        $this->assertSame(['openid', 'mcp:read'], $validated->scopes);
        $this->assertSame($this->oauthJwtClaims($jwt)['jti'], $validated->tokenId);
        $this->assertSame(self::RESOURCE, $validated->resource);
    }

    #[Test]
    public function validator_is_a_singleton(): void
    {
        $this->assertSame($this->validator(), $this->validator());
    }

    #[Test]
    public function token_for_another_audience_is_refused(): void
    {
        $jwt = $this->accessToken();

        $this->assertNull($this->validator()->validate($jwt, 'http://localhost/other'));
    }

    #[Test]
    public function token_without_resource_is_refused(): void
    {
        $jwt = $this->publicClientTokens('public-client')['access_token'];

        $this->assertNull($this->validator()->validate($jwt, self::RESOURCE));
        $this->assertNull($this->validator()->validate($jwt, 'public-client'));
    }

    #[Test]
    public function expired_token_is_refused(): void
    {
        $jwt = $this->accessToken();

        Carbon::setTestNow(Carbon::now()->addHours(2));

        $this->assertNull($this->validator()->validate($jwt, self::RESOURCE));
    }

    #[Test]
    public function revoked_token_is_refused(): void
    {
        $jwt = $this->accessToken();

        AccessToken::query()->where('id', $this->oauthJwtClaims($jwt)['jti'])->update(['revoked' => true]);

        $this->assertNull($this->validator()->validate($jwt, self::RESOURCE));
    }

    #[Test]
    public function token_of_a_revoked_client_is_refused(): void
    {
        $jwt = $this->accessToken();

        Client::query()->where('id', 'public-client')->update(['revoked' => true]);

        $this->assertNull($this->validator()->validate($jwt, self::RESOURCE));
    }

    #[Test]
    public function token_of_a_client_whose_kind_is_switched_off_is_refused(): void
    {
        $jwt = $this->accessToken();

        $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->set(AllowedClients::ADMIN_SETTING, '0');

        $this->assertNull($this->validator()->validate($jwt, self::RESOURCE));
    }

    #[Test]
    public function token_of_a_metadata_document_client_whose_id_is_not_accepted_is_refused(): void
    {
        $jwt = $this->accessToken();

        $badId = 'https://client.example.com/../../discussions/1';
        $this->database()->table('oauth_provider_clients')->insert(
            $this->clientRow($badId, false, ['http://127.0.0.1/callback'], ['source' => Client::SOURCE_METADATA_DOCUMENT])
        );
        $this->database()->table('oauth_provider_access_tokens')->update(['client_id' => $badId]);

        $this->assertNull($this->validator()->validate($jwt, self::RESOURCE));
    }

    #[Test]
    public function tampered_and_malformed_tokens_are_refused(): void
    {
        $jwt = $this->accessToken();
        [$header, $payload, $signature] = explode('.', $jwt);
        $claims = $this->oauthJwtClaims($jwt);
        $claims['sub'] = '1';
        $forged = $header.'.'.rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=').'.'.$signature;

        $this->assertNull($this->validator()->validate($forged, self::RESOURCE));
        $this->assertNull($this->validator()->validate('not-a-jwt', self::RESOURCE));
        $this->assertNull($this->validator()->validate('', self::RESOURCE));
    }

    #[Test]
    public function token_of_a_deleted_user_is_refused(): void
    {
        $jwt = $this->accessToken();

        // The token's signature and claims stay valid; only its user is gone.
        User::query()->whereKey(2)->delete();

        $this->assertNull($this->validator()->validate($jwt, self::RESOURCE));
    }

    #[Test]
    public function last_used_at_is_touched_at_most_once_a_minute(): void
    {
        $jwt = $this->accessToken();
        $tokenId = $this->oauthJwtClaims($jwt)['jti'];

        $this->assertNull(AccessToken::query()->find($tokenId)->last_used_at);

        $first = Carbon::now()->addSecond()->startOfSecond();
        Carbon::setTestNow($first);
        $this->assertNotNull($this->validator()->validate($jwt, self::RESOURCE));
        $this->assertEquals($first, AccessToken::query()->find($tokenId)->last_used_at);

        Carbon::setTestNow($first->copy()->addSeconds(30));
        $this->validator()->validate($jwt, self::RESOURCE);
        $this->assertEquals($first, AccessToken::query()->find($tokenId)->last_used_at);

        Carbon::setTestNow($first->copy()->addSeconds(61));
        $this->validator()->validate($jwt, self::RESOURCE);
        $this->assertEquals($first->copy()->addSeconds(61), AccessToken::query()->find($tokenId)->last_used_at);
    }

    #[Test]
    public function the_address_a_token_was_last_used_from_is_recorded_with_its_use(): void
    {
        $jwt = $this->accessToken();
        $tokenId = $this->oauthJwtClaims($jwt)['jti'];

        $first = Carbon::now()->addSecond()->startOfSecond();
        Carbon::setTestNow($first);
        $this->assertNotNull($this->validator()->validate($jwt, self::RESOURCE, '203.0.113.7'));
        $this->assertSame('203.0.113.7', AccessToken::query()->find($tokenId)->last_ip_address);

        // Within the minute, as last_used_at is, the address is left alone.
        Carbon::setTestNow($first->copy()->addSeconds(30));
        $this->validator()->validate($jwt, self::RESOURCE, '198.51.100.1');
        $this->assertSame('203.0.113.7', AccessToken::query()->find($tokenId)->last_ip_address);

        Carbon::setTestNow($first->copy()->addSeconds(61));
        $this->validator()->validate($jwt, self::RESOURCE, '198.51.100.1');
        $this->assertSame('198.51.100.1', AccessToken::query()->find($tokenId)->last_ip_address);
    }
}
