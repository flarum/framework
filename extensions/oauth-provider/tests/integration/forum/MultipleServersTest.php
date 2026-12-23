<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Tests\integration\forum;

use Flarum\Extend;
use Flarum\Http\UrlGenerator;
use Flarum\OAuthProvider\Extend\Resource;
use Flarum\OAuthProvider\Extend\Scope;
use Flarum\OAuthProvider\KeyManager;
use Flarum\OAuthProvider\Models\AccessToken;
use Flarum\OAuthProvider\ResourceServer\TokenValidator;
use Flarum\OAuthProvider\Testing\InteractsWithOAuth;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * Several servers (containers, pods) behind one forum: one database, but a
 * storage directory of their own that a deploy replaces.
 */
class MultipleServersTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use InteractsWithOAuth;

    protected const string RESOURCE = 'http://localhost/mcp';

    /** @var array<string, string> */
    protected array $storage = [];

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

    /**
     * Gives the following requests the named server's own storage directory.
     */
    protected function onServer(string $name): void
    {
        $container = $this->app()->getContainer();
        $container->bind(KeyManager::class, fn () => $container->build(ServerLocalKeyManager::class));

        ServerLocalKeyManager::$directory = $this->storage[$name] ??= sys_get_temp_dir().'/oauth-provider-server-'.$name.'-'.bin2hex(random_bytes(4));
    }

    protected function tokens(): array
    {
        return $this->publicClientTokens('public-client', ['scope' => 'openid mcp:read', 'resource' => self::RESOURCE]);
    }

    #[Test]
    public function an_access_token_issued_by_one_server_is_accepted_by_another(): void
    {
        $this->onServer('a');
        $tokens = $this->tokens();

        $this->onServer('b');
        $validated = $this->app()->getContainer()->make(TokenValidator::class)->validate($tokens['access_token'], self::RESOURCE);

        $this->assertNotNull($validated, 'Server B rejects a token server A issued');
    }

    #[Test]
    public function a_code_issued_by_one_server_is_exchanged_on_another(): void
    {
        $this->onServer('a');
        $code = $this->publicClientCode('public-client');

        $this->onServer('b');
        $response = $this->exchangeCode('public-client', $code);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_refresh_token_issued_by_one_server_is_accepted_by_another(): void
    {
        $this->onServer('a');
        $tokens = $this->tokens();

        $this->onServer('b');
        $response = $this->refresh('public-client', $tokens['refresh_token']);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function revoking_on_another_server_revokes_the_token(): void
    {
        $this->onServer('a');
        $tokens = $this->tokens();

        $this->onServer('b');
        $response = $this->send($this->request('POST', '/oauth/revoke', ['json' => ['token' => $tokens['access_token'], 'client_id' => 'public-client']]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue(
            AccessToken::query()->findOrFail($this->oauthJwtClaims($tokens['access_token'])['jti'])->revoked,
            'Server B answers 200 but leaves the token valid'
        );
    }

    #[Test]
    public function every_server_publishes_the_same_keys(): void
    {
        $this->onServer('a');
        $a = $this->oauthJson($this->send($this->request('GET', '/.well-known/jwks.json')));

        $this->onServer('b');
        $b = $this->oauthJson($this->send($this->request('GET', '/.well-known/jwks.json')));

        $this->assertSame($a, $b);
    }

    #[Test]
    public function tokens_name_the_key_that_signed_them(): void
    {
        $this->onServer('a');
        $tokens = $this->tokens();
        $kids = array_column($this->oauthJson($this->send($this->request('GET', '/.well-known/jwks.json')))['keys'], 'kid');

        foreach (['access_token', 'id_token'] as $type) {
            $header = json_decode(base64_decode(strtr(explode('.', $tokens[$type])[0], '-_', '+/')), true);

            $this->assertContains($header['kid'] ?? null, $kids, "The $type names no key in the JWKS");
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->storage as $directory) {
            array_map('unlink', glob($directory.'/{,.}*[!.]*', GLOB_BRACE) ?: []);
            @rmdir($directory);
        }

        parent::tearDown();
    }
}

/**
 * A key manager whose local storage is that of the server the test talks to.
 */
class ServerLocalKeyManager extends KeyManager
{
    public static string $directory = '';

    protected function directory(): string
    {
        return static::$directory;
    }
}
