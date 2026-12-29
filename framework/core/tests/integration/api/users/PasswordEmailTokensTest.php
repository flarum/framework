<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\users;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\EmailToken;
use Flarum\User\PasswordToken;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class PasswordEmailTokensTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    #[Test]
    public function actor_has_no_tokens_by_default()
    {
        $this->app();

        $this->assertEquals(0, PasswordToken::query()->where('user_id', 2)->count());
        $this->assertEquals(0, EmailToken::query()->where('user_id', 2)->count());
    }

    #[Test]
    public function password_tokens_are_generated_when_requesting_password_reset()
    {
        $response = $this->send(
            $this->request('POST', '/api/forgot', [
                'authenticatedAs' => 2,
                'json' => [
                    'email' => 'normal@machine.local'
                ]
            ])
        );

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals(1, PasswordToken::query()->where('user_id', 2)->count());
    }

    #[Test]
    public function password_tokens_are_deleted_after_password_reset()
    {
        $this->app();

        // Request password change to generate a token.
        $response = $this->send(
            $this->request('POST', '/api/forgot', [
                'authenticatedAs' => 2,
                'json' => [
                    'email' => 'normal@machine.local'
                ]
            ])
        );

        // Additional Tokens
        PasswordToken::generate(2)->save();
        PasswordToken::generate(2)->save();

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals(3, PasswordToken::query()->where('user_id', 2)->count());

        // Use a token to reset password
        $response = $this->send(
            $request = $this->requestWithCsrfToken(
                $this->request('POST', '/reset', [
                    'authenticatedAs' => 2,
                ])->withParsedBody([
                    'passwordToken' => PasswordToken::query()->latest()->first()->token,
                    'password' => 'new-password',
                    'password_confirmation' => 'new-password',
                ])
            )
        );

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertEquals(0, PasswordToken::query()->where('user_id', 2)->count());
    }

    #[Test]
    public function email_tokens_are_generated_when_requesting_email_change()
    {
        $response = $this->send(
            $this->request('PATCH', '/api/users/2', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => [
                        'type' => 'users',
                        'attributes' => [
                            'email' => 'new-normal@machine.local'
                        ]
                    ],
                    'meta' => [
                        'password' => 'too-obscure'
                    ]
                ]
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), $response->getBody());
        $this->assertEquals(1, EmailToken::query()->where('user_id', 2)->count());
    }

    #[Test]
    public function email_tokens_are_deleted_when_confirming_email()
    {
        $this->app();

        EmailToken::generate('new-normal2@machine.local', 2)->save();
        EmailToken::generate('new-normal3@machine.local', 2)->save();
        $token = EmailToken::generate('new-normal@machine.local', 2);
        $token->save();

        $response = $this->send(
            $this->requestWithCsrfToken(
                $this->request('POST', '/confirm/'.$token->token, [
                    'authenticatedAs' => 2
                ])
            )
        );

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertEquals(0, EmailToken::query()->where('user_id', 2)->count());
    }

    #[Test]
    public function email_tokens_are_deleted_after_password_reset()
    {
        $this->app();

        // Request password change to generate a token.
        $response = $this->send(
            $this->request('POST', '/api/forgot', [
                'authenticatedAs' => 2,
                'json' => [
                    'email' => 'normal@machine.local'
                ]
            ])
        );

        // Additional Tokens
        EmailToken::generate('new-normal@machine.local', 2)->save();
        EmailToken::generate('new-normal@machine.local', 2)->save();

        $this->assertEquals(204, $response->getStatusCode());
        $this->assertEquals(2, EmailToken::query()->where('user_id', 2)->count());

        // Use a token to reset password
        $response = $this->send(
            $request = $this->requestWithCsrfToken(
                $this->request('POST', '/reset', [
                    'authenticatedAs' => 2,
                ])->withParsedBody([
                    'passwordToken' => PasswordToken::query()->latest()->first()->token,
                    'password' => 'new-password',
                    'password_confirmation' => 'new-password',
                ])
            )
        );

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertEquals(0, EmailToken::query()->where('user_id', 2)->count());
    }

    #[Test]
    public function password_tokens_are_deleted_when_confirming_email()
    {
        $this->app();

        PasswordToken::generate(2)->save();
        PasswordToken::generate(2)->save();

        $token = EmailToken::generate('new-normal@machine.local', 2);
        $token->save();

        $response = $this->send(
            $this->requestWithCsrfToken(
                $this->request('POST', '/confirm/'.$token->token, [
                    'authenticatedAs' => 2
                ])
            )
        );

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertEquals(0, PasswordToken::query()->where('user_id', 2)->count());
    }

    #[Test]
    public function confirming_an_email_someone_else_has_taken_shows_an_error()
    {
        $this->app();

        $token = EmailToken::generate('admin@machine.local', 2);
        $token->save();

        $response = $this->send(
            $this->requestWithCsrfToken(
                $this->request('POST', '/confirm/'.$token->token)
            )
        );

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertStringEndsWith('/confirm/'.$token->token, $response->getHeaderLine('Location'));
        $this->assertEquals('normal@machine.local', User::query()->find(2)->email);

        $page = $this->send(
            $this->request('GET', '/confirm/'.$token->token, ['cookiesFrom' => $response])
        );

        $this->assertEquals(200, $page->getStatusCode());
        $this->assertStringContainsString('The email has already been taken.', $page->getBody()->getContents());
    }
}
