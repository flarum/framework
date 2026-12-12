<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Http\AccessToken;
use Flarum\Http\DeveloperAccessToken;
use Flarum\Http\SessionAccessToken;
use Flarum\Realtime\Websocket\Settings;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ChannelAuthBindingTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-realtime');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(), // id 2
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Open', 'user_id' => 1, 'created_at' => Carbon::now(), 'comment_count' => 1, 'is_private' => false],
            ],
        ]);
    }

    #[Test]
    public function a_member_may_join_their_own_channel(): void
    {
        $this->assertSame(200, $this->authorize('private-user=2'));
    }

    #[Test]
    public function the_session_token_is_signed_into_the_subscription(): void
    {
        $response = $this->send($this->request('POST', '/api/websocket/auth', [
            'authenticatedAs' => 2,
            'json' => ['channel_name' => 'private-user=2', 'socket_id' => '123.456'],
        ]));

        $body = json_decode((string) $response->getBody(), true);
        $tokenId = AccessToken::query()->where('user_id', 2)->value('id');

        $this->assertNotNull($tokenId);
        $this->assertSame(json_encode(['user' => 2, 'token' => $tokenId]), $body['channel_data']);

        // Signed, so a client can't change or drop it.
        $secret = $this->app()->getContainer()->make(Settings::class)->appSecret;
        $this->assertSame(hash_hmac('sha256', "123.456:private-user=2:{$body['channel_data']}", $secret), explode(':', $body['auth'])[1]);
    }

    #[Test]
    public function a_browser_sessions_token_is_signed_into_the_subscription(): void
    {
        $login = $this->send($this->requestWithCsrfToken($this->request('POST', '/login', [
            'json' => ['identification' => 'normal', 'password' => 'too-obscure'],
        ])));

        $this->assertSame(200, $login->getStatusCode());

        $response = $this->send($this->requestWithCookiesFrom(
            $this->request('POST', '/api/websocket/auth', [
                'json' => ['channel_name' => 'private-user=2', 'socket_id' => '123.456'],
            ]),
            $login
        ));

        $body = json_decode((string) $response->getBody(), true);
        $tokenId = AccessToken::query()->where('user_id', 2)->where('type', SessionAccessToken::$type)->value('id');

        $this->assertNotNull($tokenId);
        $this->assertSame(json_encode(['user' => 2, 'token' => $tokenId]), $body['channel_data']);
    }

    #[Test]
    public function a_header_token_is_signed_into_the_subscription(): void
    {
        $this->app();
        $token = DeveloperAccessToken::generate(2);
        $token->save();

        $response = $this->send(
            $this->request('POST', '/api/websocket/auth', [
                'json' => ['channel_name' => 'private-user=2', 'socket_id' => '123.456'],
            ])->withHeader('Authorization', 'Token '.$token->token)
        );

        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(json_encode(['user' => 2, 'token' => $token->id]), $body['channel_data']);
    }

    #[Test]
    public function the_api_key_is_signed_into_the_subscription(): void
    {
        $this->app();
        $this->database()->table('api_keys')->insert(['id' => 30, 'key' => 'test-api-key', 'user_id' => 2, 'created_at' => Carbon::now()]);

        $response = $this->send(
            $this->request('POST', '/api/websocket/auth', [
                'json' => ['channel_name' => 'private-user=2', 'socket_id' => '123.456'],
            ])->withHeader('Authorization', 'Token test-api-key')
        );

        $body = json_decode((string) $response->getBody(), true);

        $this->assertSame(json_encode(['user' => 2, 'apiKey' => 30]), $body['channel_data']);
    }

    /**
     * The websocket server identifies the user behind a socket by the user
     * channel's exact name (for typing relays, and for a signature without a
     * binding), so there must be only one spelling of each.
     */
    #[Test]
    #[DataProvider('otherSpellings')]
    public function another_spelling_of_their_id_is_refused(string $channel): void
    {
        $this->assertSame(403, $this->authorize($channel));
    }

    public static function otherSpellings(): array
    {
        return [
            ['private-user=02'],
            ['private-user=002'],
        ];
    }

    #[Test]
    #[DataProvider('otherPrivateChannels')]
    public function the_binding_is_signed_into_every_private_channel(string $channel): void
    {
        $body = $this->auth($channel, 2);
        $tokenId = AccessToken::query()->where('user_id', 2)->value('id');

        $this->assertSame(json_encode(['user' => 2, 'token' => $tokenId]), $body['channel_data'] ?? null);

        $secret = $this->app()->getContainer()->make(Settings::class)->appSecret;
        $this->assertSame(hash_hmac('sha256', "123.456:$channel:{$body['channel_data']}", $secret), explode(':', $body['auth'])[1]);
    }

    public static function otherPrivateChannels(): array
    {
        return [
            ['private-typing=1'],
        ];
    }

    #[Test]
    public function a_channel_name_cannot_reach_the_binding(): void
    {
        $this->assertSame(403, $this->authorize('private-binding=1'));
    }

    public static function channelsNamingOtherMethods(): array
    {
        return [
            ['private-handle=1'],
            ['private-online=1'],
            ['private-typingActivity=1'],
            ['private-indexTypingTag=1'],
            ['presence-handle'],
            ['presence-user'],
            ['presence-typing'],
        ];
    }

    #[Test]
    #[DataProvider('channelsNamingOtherMethods')]
    public function a_channel_name_only_reaches_its_own_check(string $channel): void
    {
        $this->assertSame(403, $this->authorize($channel));
    }

    #[Test]
    public function a_guests_subscription_carries_no_binding(): void
    {
        $body = $this->auth('private-typing=1', null);

        $this->assertArrayHasKey('auth', $body);
        $this->assertArrayNotHasKey('channel_data', $body);
    }

    #[Test]
    public function the_token_is_signed_into_a_presence_subscription(): void
    {
        $body = $this->auth('presence-online', 2);
        $tokenId = AccessToken::query()->where('user_id', 2)->value('id');

        $this->assertSame(
            ['user_id' => '2', 'user_info' => ['displayName' => 'normal'], 'token' => $tokenId],
            json_decode($body['channel_data'], true)
        );
    }

    private function auth(string $channel, ?int $userId): array
    {
        $response = $this->send($this->request('POST', '/api/websocket/auth', array_filter([
            'authenticatedAs' => $userId,
            'json' => ['channel_name' => $channel, 'socket_id' => '123.456'],
        ])));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true);
    }

    private function authorize(string $channel): int
    {
        return $this->send($this->request('POST', '/api/websocket/auth', [
            'authenticatedAs' => 2,
            'json' => ['channel_name' => $channel, 'socket_id' => '123.456'],
        ]))->getStatusCode();
    }
}
