<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Flarum\Extend;
use Flarum\Forum\Auth\ResponseFactory;
use Flarum\Http\AccessToken;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Event\Registered;
use Flarum\User\LoginProvider;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class RegisterTest extends TestCase
{
    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        $this->extend(
            (new Extend\Csrf)->exemptRoute('register')
        );
    }

    #[Test]
    public function cant_register_without_data()
    {
        $response = $this->send(
            $this->request('POST', '/register')
        );

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);

        // The response body should contain details about the failed validation
        $this->assertJson($body);
        $this->assertEquals([
            'errors' => [
                [
                    'status' => '422',
                    'code' => 'validation_error',
                    'detail' => 'The username field is required.',
                    'source' => ['pointer' => '/data/attributes/username'],
                ],
                [
                    'status' => '422',
                    'code' => 'validation_error',
                    'detail' => 'The email field is required.',
                    'source' => ['pointer' => '/data/attributes/email'],
                ],
                [
                    'status' => '422',
                    'code' => 'validation_error',
                    'detail' => 'The password field is required.',
                    'source' => ['pointer' => '/data/attributes/password'],
                ],
            ],
        ], json_decode($body, true));
    }

    #[Test]
    public function can_register_with_data()
    {
        $response = $this->send(
            $this->request('POST', '/register', [
                'json' => [
                    'username' => 'test',
                    'password' => 'too-obscure',
                    'email' => 'test@machine.local',
                ]
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        /** @var User $user */
        $user = User::where('username', 'test')->firstOrFail();

        $this->assertEquals(0, $user->is_email_confirmed);
        $this->assertEquals('test', $user->username);
        $this->assertEquals('test@machine.local', $user->email);
    }

    /**
     * Another visitor can claim the account as soon as it is saved: before its
     * provider is linked, or while listeners send the activation email.
     */
    public static function claimedDuringSignUpProvider(): array
    {
        return [
            'password, claimed by the time listeners run' => [Registered::class, false],
            'provider, claimed by the time listeners run' => [Registered::class, true],
            'provider, claimed before it is linked' => ['eloquent.created: '.User::class, true],
        ];
    }

    #[Test]
    #[DataProvider('claimedDuringSignUpProvider')]
    public function signing_up_gives_no_access_to_an_account_its_owner_claims_meanwhile(string $event, bool $withProvider): void
    {
        $this->extend(
            (new Extend\Event)->listen($event, function () {
                $this->app()->getContainer()->make(ResponseFactory::class)->make('google', 'google-victim', function ($registration) {
                    $registration->provideTrustedEmail('victim@example.com');
                });
            })
        );

        $response = $this->register(
            ['username' => 'squatter', 'email' => 'victim@example.com'],
            $withProvider ? [] : null
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringNotContainsString('remember=', implode(' ', $response->getHeader('Set-Cookie')));

        $user = User::where('username', 'squatter')->firstOrFail();
        $this->assertTrue($user->is_email_confirmed);
        $this->assertEquals(['google-victim'], LoginProvider::where('user_id', $user->id)->pluck('identifier')->all());
        $this->assertEquals(1, AccessToken::where('user_id', $user->id)->count());
    }

    public static function confirmedAtSignUpProvider(): array
    {
        return [
            'password, confirmed by a listener' => [null],
            'provider, confirmed by a listener' => [[]],
            'provider that vouched for the email' => [['email' => 'new@example.com']],
            'token of no provider that vouched for the email' => [['email' => 'new@example.com'], ''],
        ];
    }

    #[Test]
    #[DataProvider('confirmedAtSignUpProvider')]
    public function signing_up_logs_in_to_an_account_that_is_confirmed_at_once(?array $provided, string $provider = 'discord'): void
    {
        $this->extend(
            (new Extend\Event)->listen(Registered::class, function (Registered $event) {
                $event->user->activate();
                $event->user->save();
            })
        );

        $response = $this->register(['username' => 'newcomer', 'email' => 'new@example.com'], $provided, $provider);

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertStringContainsString('remember=', implode(' ', $response->getHeader('Set-Cookie')));

        $user = User::where('username', 'newcomer')->firstOrFail();
        $this->assertTrue($user->is_email_confirmed);
        $this->assertEquals(1, AccessToken::where('user_id', $user->id)->count());
    }

    /**
     * @param array<string, string>|null $provided What a login provider vouched for, or null to sign up with a password.
     */
    private function register(array $attributes, ?array $provided, string $provider = 'discord'): ResponseInterface
    {
        $this->app();

        if ($provided === null) {
            $attributes['password'] = 'too-obscure';
        } else {
            $token = RegistrationToken::generate($provider, 'registrant', $provided, []);
            $token->save();
            $attributes['token'] = $token->token;
        }

        return $this->send($this->request('POST', '/register', ['json' => $attributes]));
    }
}
