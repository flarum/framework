<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\OAuthProvider\Tests\integration\forum;

use Flarum\Extend;
use Flarum\OAuthProvider\Access\MemberAccess;
use Flarum\OAuthProvider\Models\AccessToken;
use Flarum\OAuthProvider\Models\Consent;
use Flarum\OAuthProvider\Models\RefreshToken;
use Flarum\OAuthProvider\Server\Repository\AuthCodeRepository;
use Flarum\OAuthProvider\Server\Repository\RefreshTokenRepository;
use Flarum\OAuthProvider\Testing\InteractsWithOAuth;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * The tokens issued from one authorization code, through every refresh, form
 * a family: one-time use of codes and refresh tokens is enforced atomically,
 * and a replay or a revocation revokes that family and nothing else.
 */
class TokenFamilyTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use InteractsWithOAuth;

    public function setUp(): void
    {
        parent::setUp();

        $this->extend(
            (new Extend\Csrf())
                ->exemptRoute('login')
                ->exemptRoute('oauthProvider.authorize')
                ->exemptRoute('oauthProvider.authorize.post'),
        );

        $this->extension('flarum-oauth-provider');

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            'oauth_provider_clients' => [
                $this->clientRow('public-client', false),
                $this->clientRow('other-client', false),
            ],
        ]);
    }

    protected function accessTokenRow(string $jwt): AccessToken
    {
        return AccessToken::query()->findOrFail($this->oauthJwtClaims($jwt)['jti']);
    }

    protected function assertFamilyRevoked(string $accessToken): void
    {
        $row = $this->accessTokenRow($accessToken);

        $this->assertTrue($row->revoked, 'The access token must be revoked');
        $this->assertTrue(RefreshToken::query()->where('access_token_id', $row->id)->firstOrFail()->revoked, 'The refresh token must be revoked');
    }

    /**
     * Both requests checked the code before either had used it up: the check
     * reads a stale "not yet used".
     */
    protected function codeChecksAreStale(): void
    {
        $this->app()->getContainer()->instance(AuthCodeRepository::class, new class($this->access()) extends AuthCodeRepository {
            public function isAuthCodeRevoked($codeId): bool
            {
                return false;
            }
        });
    }

    /**
     * Both requests checked the refresh token before either had rotated it.
     */
    protected function refreshChecksAreStale(): void
    {
        $this->app()->getContainer()->instance(RefreshTokenRepository::class, new class($this->access()) extends RefreshTokenRepository {
            public function isRefreshTokenRevoked($tokenId): bool
            {
                return false;
            }
        });
    }

    protected function access(): MemberAccess
    {
        return $this->app()->getContainer()->make(MemberAccess::class);
    }

    #[Test]
    public function racing_code_exchanges_issue_tokens_only_once(): void
    {
        $code = $this->publicClientCode('public-client');
        $this->codeChecksAreStale();

        $first = $this->exchangeCode('public-client', $code);
        $second = $this->exchangeCode('public-client', $code);

        $this->assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        $this->assertSame(400, $second->getStatusCode(), 'The second exchange of one code must fail: '.$second->getBody());
        $this->assertSame('invalid_grant', $this->oauthJson($second)['error']);
        $this->assertSame(1, AccessToken::query()->count(), 'Only one exchange may issue tokens');

        // The code was presented twice: what it was exchanged for is revoked.
        $this->assertFamilyRevoked($this->oauthJson($first)['access_token']);
    }

    #[Test]
    public function a_replayed_code_revokes_the_tokens_issued_from_it(): void
    {
        $code = $this->publicClientCode('public-client');
        $issued = $this->oauthJson($this->exchangeCode('public-client', $code));
        $refreshed = $this->refresh('public-client', $issued['refresh_token']);
        $this->assertSame(200, $refreshed->getStatusCode(), (string) $refreshed->getBody());
        $current = $this->oauthJson($refreshed);
        $unrelated = $this->publicClientTokens('public-client');

        $replay = $this->exchangeCode('public-client', $code);

        $this->assertSame(400, $replay->getStatusCode());
        $this->assertSame('invalid_grant', $this->oauthJson($replay)['error']);
        $this->assertFamilyRevoked($issued['access_token']);
        $this->assertFamilyRevoked($current['access_token']);
        $this->assertFalse($this->accessTokenRow($unrelated['access_token'])->revoked, 'Tokens from another authorization are left alone');
    }

    #[Test]
    public function racing_refreshes_of_one_token_succeed_only_once(): void
    {
        $tokens = $this->publicClientTokens('public-client');
        $this->refreshChecksAreStale();

        $first = $this->refresh('public-client', $tokens['refresh_token']);
        $second = $this->refresh('public-client', $tokens['refresh_token']);

        $this->assertSame(200, $first->getStatusCode(), (string) $first->getBody());
        $this->assertSame(400, $second->getStatusCode(), 'The second refresh with one token must fail: '.$second->getBody());
        $this->assertSame('invalid_grant', $this->oauthJson($second)['error']);
        $this->assertFamilyRevoked($this->oauthJson($first)['access_token']);
    }

    #[Test]
    public function a_code_replayed_while_its_tokens_are_being_issued_still_revokes_them(): void
    {
        $code = $this->publicClientCode('public-client');
        $replay = null;

        // B presents the code after A used it up but before A stored its tokens.
        $this->app()->getContainer()->instance(AuthCodeRepository::class, new class(function () use ($code, &$replay): void {
            $replay = $this->exchangeCode('public-client', $code);
        }, $this->access()) extends AuthCodeRepository {
            public function __construct(protected ?\Closure $afterConsume, MemberAccess $access)
            {
                parent::__construct($access);
            }

            public function consumeAuthCode(string $codeId): bool
            {
                $consumed = parent::consumeAuthCode($codeId);
                $hook = $this->afterConsume;
                $this->afterConsume = null;
                $hook && $hook();

                return $consumed;
            }
        });

        $first = $this->exchangeCode('public-client', $code);

        $this->assertSame(400, $replay?->getStatusCode());
        $this->assertSame(0, AccessToken::query()->where('revoked', false)->count(), 'No token issued from a replayed code may stay valid: '.$first->getBody());
        $this->assertSame(0, RefreshToken::query()->where('revoked', false)->count());
        $this->assertSame(400, $first->getStatusCode());
    }

    #[Test]
    public function a_refresh_token_reused_while_its_successor_is_being_issued_still_revokes_it(): void
    {
        $tokens = $this->publicClientTokens('public-client');
        $reuse = null;

        $this->app()->getContainer()->instance(RefreshTokenRepository::class, new class(function () use ($tokens, &$reuse): void {
            $reuse = $this->refresh('public-client', $tokens['refresh_token']);
        }, $this->access()) extends RefreshTokenRepository {
            public function __construct(protected ?\Closure $afterConsume, MemberAccess $access)
            {
                parent::__construct($access);
            }

            public function consumeRefreshToken(string $tokenId): bool
            {
                $consumed = parent::consumeRefreshToken($tokenId);
                $hook = $this->afterConsume;
                $this->afterConsume = null;
                $hook && $hook();

                return $consumed;
            }
        });

        $first = $this->refresh('public-client', $tokens['refresh_token']);

        $this->assertSame(400, $reuse?->getStatusCode());
        $this->assertSame(0, AccessToken::query()->where('revoked', false)->count(), 'No token of a reused grant may stay valid: '.$first->getBody());
        $this->assertSame(0, RefreshToken::query()->where('revoked', false)->count());
        $this->assertSame(400, $first->getStatusCode());
    }

    #[Test]
    public function refresh_token_reuse_only_revokes_its_own_grant(): void
    {
        $reused = $this->publicClientTokens('public-client');
        $otherSession = $this->publicClientTokens('public-client');

        $this->assertSame(200, $this->refresh('public-client', $reused['refresh_token'])->getStatusCode());
        $reuse = $this->refresh('public-client', $reused['refresh_token']);
        $this->assertSame('invalid_grant', $this->oauthJson($reuse)['error']);

        $this->assertFalse($this->accessTokenRow($otherSession['access_token'])->revoked, 'Another sign-in of the same user and client must survive');
        $this->assertSame(200, $this->refresh('public-client', $otherSession['refresh_token'])->getStatusCode());
    }

    #[Test]
    public function a_code_exchanged_after_a_disconnect_is_told_its_grant_was_revoked(): void
    {
        $code = $this->publicClientCode('public-client');

        Consent::revokeAllFor(2);

        // The client never used the code: telling it so would send its
        // developers looking for a replay that never happened.
        $this->assertGrantRevoked($this->exchangeCode('public-client', $code));
    }

    #[Test]
    public function a_refresh_after_a_disconnect_is_told_its_grant_was_revoked(): void
    {
        $tokens = $this->publicClientTokens('public-client');

        Consent::revokeAllFor(2);

        $this->assertGrantRevoked($this->refresh('public-client', $tokens['refresh_token']));
    }

    #[Test]
    public function a_replayed_code_or_refresh_token_is_still_told_it_was_used(): void
    {
        $code = $this->publicClientCode('public-client');
        $tokens = $this->oauthJson($this->exchangeCode('public-client', $code));

        $replayedCode = $this->exchangeCode('public-client', $code);
        $this->assertSame(400, $replayedCode->getStatusCode());
        $this->assertStringContainsString('already been used', $this->oauthJson($replayedCode)['hint']);

        $fresh = $this->publicClientTokens('public-client');
        $this->assertSame(200, $this->refresh('public-client', $fresh['refresh_token'])->getStatusCode());

        $reused = $this->refresh('public-client', $fresh['refresh_token']);
        $this->assertSame(400, $reused->getStatusCode());
        $this->assertStringContainsString('already been used', $this->oauthJson($reused)['hint']);
        $this->assertArrayHasKey('access_token', $tokens);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tokenTypes(): array
    {
        return ['access token' => ['access_token'], 'refresh token' => ['refresh_token']];
    }

    #[Test]
    #[DataProvider('tokenTypes')]
    public function revoking_a_rotated_token_revokes_its_successors(string $type): void
    {
        $first = $this->publicClientTokens('public-client');
        $current = $this->oauthJson($this->refresh('public-client', $first['refresh_token']));
        $otherSession = $this->publicClientTokens('public-client');
        $this->assertSame(200, $this->userInfoStatus($current['access_token']));

        $this->revokeToken($first[$type]);

        $this->assertSame(401, $this->userInfoStatus($current['access_token']));
        $this->assertGrantRevoked($this->refresh('public-client', $current['refresh_token']));

        $this->assertSame(200, $this->userInfoStatus($otherSession['access_token']), 'Another sign-in of the same user and client must survive');
        $this->assertSame(200, $this->refresh('public-client', $otherSession['refresh_token'])->getStatusCode());
    }

    #[Test]
    #[DataProvider('tokenTypes')]
    public function another_client_revoking_a_rotated_token_revokes_nothing(string $type): void
    {
        $first = $this->publicClientTokens('public-client');
        $current = $this->oauthJson($this->refresh('public-client', $first['refresh_token']));

        $this->revokeToken($first[$type], 'other-client');

        $this->assertSame(200, $this->userInfoStatus($current['access_token']));
        $this->assertSame(200, $this->refresh('public-client', $current['refresh_token'])->getStatusCode());
    }

    #[Test]
    #[DataProvider('tokenTypes')]
    public function a_token_revoked_while_its_successor_is_being_issued_revokes_it_too(string $type): void
    {
        $tokens = $this->publicClientTokens('public-client');

        $this->app()->getContainer()->instance(RefreshTokenRepository::class, new class(fn () => $this->revokeToken($tokens[$type]), $this->access()) extends RefreshTokenRepository {
            public function __construct(protected ?\Closure $afterConsume, MemberAccess $access)
            {
                parent::__construct($access);
            }

            public function consumeRefreshToken(string $tokenId): bool
            {
                $consumed = parent::consumeRefreshToken($tokenId);
                $hook = $this->afterConsume;
                $this->afterConsume = null;
                $hook && $hook();

                return $consumed;
            }
        });

        $this->assertGrantRevoked($this->refresh('public-client', $tokens['refresh_token']));
        $this->assertSame(0, AccessToken::query()->where('revoked', false)->count());
        $this->assertSame(0, RefreshToken::query()->where('revoked', false)->count());
    }

    #[Test]
    #[DataProvider('tokenTypes')]
    public function revoking_a_token_that_records_no_grant_revokes_its_pair(string $type): void
    {
        $tokens = $this->publicClientTokens('public-client');
        $unrelated = $this->publicClientTokens('public-client');
        AccessToken::query()->update(['grant_id' => null]);
        RefreshToken::query()->update(['grant_id' => null]);

        $this->revokeToken($tokens[$type]);

        $this->assertFamilyRevoked($tokens['access_token']);
        $this->assertFalse($this->accessTokenRow($unrelated['access_token'])->revoked);
    }

    protected function revokeToken(string $token, string $clientId = 'public-client'): void
    {
        $response = $this->send($this->request('POST', '/oauth/revoke', ['json' => ['token' => $token, 'client_id' => $clientId]]));

        $this->assertSame(200, $response->getStatusCode());
    }

    protected function userInfoStatus(string $accessToken): int
    {
        return $this->send(
            $this->request('GET', '/oauth/userinfo')->withHeader('Authorization', 'Bearer '.$accessToken)
        )->getStatusCode();
    }

    protected function assertGrantRevoked(ResponseInterface $response): void
    {
        $this->assertSame(400, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame('invalid_grant', $this->oauthJson($response)['error']);
        $this->assertSame('This grant has been revoked.', $this->oauthJson($response)['hint']);
    }
}
