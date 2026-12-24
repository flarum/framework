<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Tests\integration\forum;

use Flarum\Extend;
use Flarum\OAuthProvider\Testing\InteractsWithOAuth;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\DisplayName\DriverInterface;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ProfileClaimsTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use InteractsWithOAuth;

    public function setUp(): void
    {
        parent::setUp();

        $this->setting('display_name_driver', 'custom');

        $this->extend(
            (new Extend\Csrf())
                ->exemptRoute('login')
                ->exemptRoute('oauthProvider.authorize')
                ->exemptRoute('oauthProvider.authorize.post'),
            (new Extend\User())
                ->displayNameDriver('custom', CustomDisplayNameDriver::class),
        );

        $this->extension('flarum-oauth-provider');

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            'oauth_provider_clients' => [$this->clientRow('public-client', false)],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function userinfo(string $accessToken): array
    {
        $response = $this->send($this->request('GET', '/oauth/userinfo')->withHeader('Authorization', 'Bearer '.$accessToken));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->oauthJson($response);
    }

    #[Test]
    public function userinfo_tells_the_username_from_the_display_name(): void
    {
        $tokens = $this->publicClientTokens('public-client', ['scope' => 'openid profile']);
        $claims = $this->userinfo($tokens['access_token']);

        $this->assertSame('normal', $claims['preferred_username'] ?? null);
        $this->assertSame('Display name of normal', $claims['name']);
    }

    #[Test]
    public function the_id_token_tells_the_username_from_the_display_name(): void
    {
        $tokens = $this->publicClientTokens('public-client', ['scope' => 'openid profile']);
        $claims = $this->oauthJwtClaims($tokens['id_token']);

        $this->assertSame('normal', $claims['preferred_username'] ?? null);
        $this->assertSame('Display name of normal', $claims['name']);
    }

    #[Test]
    public function the_username_needs_the_profile_scope(): void
    {
        $tokens = $this->publicClientTokens('public-client', ['scope' => 'openid email']);

        $this->assertArrayNotHasKey('preferred_username', $this->userinfo($tokens['access_token']));
        $this->assertArrayNotHasKey('preferred_username', $this->oauthJwtClaims($tokens['id_token']));
    }

    #[Test]
    public function discovery_lists_the_username_claim(): void
    {
        $body = $this->oauthJson($this->send($this->request('GET', '/.well-known/openid-configuration')));

        $this->assertContains('preferred_username', $body['claims_supported']);
    }
}

class CustomDisplayNameDriver implements DriverInterface
{
    public function displayName(User $user): string
    {
        return 'Display name of '.$user->username;
    }
}
