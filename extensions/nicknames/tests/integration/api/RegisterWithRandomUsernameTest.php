<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Nicknames\Tests\Integration\Api;

use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class RegisterWithRandomUsernameTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-nicknames');

        $this->extend(
            (new Extend\Csrf)->exemptRoute('users.create')
        );

        $this->prepareDatabase([
            User::class => [
                $this->normalUser()
            ],
        ]);

        $this->setting('display_name_driver', 'nickname');
        $this->setting('flarum-nicknames.set_on_registration', true);
        $this->setting('flarum-nicknames.random_username', true);
    }

    #[Test]
    public function can_register_with_nickname_and_random_username()
    {
        $response = $this->send(
            $this->request('POST', '/api/users', [
                'json' => [
                    'data' => [
                        'attributes' => [
                            // No username sent - backend will generate it automatically
                            'nickname' => 'John Doe',
                            'email' => 'john@example.com',
                            'password' => 'secure_password_123',
                        ],
                    ],
                ],
            ])
        );

        $body = $response->getBody()->getContents();

        $this->assertEquals(201, $response->getStatusCode());

        $data = json_decode($body, true)['data'];
        $user = User::find($data['id']);

        // Verify username was auto-generated
        $this->assertMatchesRegularExpression('/^user_[a-f0-9]{8}$/', $user->username);
        $this->assertEquals('John Doe', $user->nickname);
    }

    #[Test]
    public function can_provide_manual_username_when_randomization_enabled()
    {
        $response = $this->send(
            $this->request('POST', '/api/users', [
                'json' => [
                    'data' => [
                        'attributes' => [
                            'username' => 'johndoe',
                            'nickname' => 'John Doe',
                            'email' => 'john@example.com',
                            'password' => 'secure_password_123',
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(201, $response->getStatusCode());

        $user = User::find(json_decode($response->getBody()->getContents(), true)['data']['id']);

        // Should use provided username
        $this->assertEquals('johndoe', $user->username);
    }

    #[Test]
    public function generated_usernames_are_unique()
    {
        $usernames = [];

        for ($i = 0; $i < 5; $i++) {
            $response = $this->send(
                $this->request('POST', '/api/users', [
                    'json' => [
                        'data' => [
                            'attributes' => [
                                // No username sent
                                'nickname' => "User $i",
                                'email' => "user$i@example.com",
                                'password' => 'secure_password_123',
                            ],
                        ],
                    ],
                ])
            );

            $user = User::find(json_decode($response->getBody()->getContents(), true)['data']['id']);
            $usernames[] = $user->username;
        }

        $this->assertEquals(5, count(array_unique($usernames)));
    }

    #[Test]
    public function username_validation_still_works_when_randomization_enabled()
    {
        // Try to register with an invalid username (too short)
        $response = $this->send(
            $this->request('POST', '/api/users', [
                'json' => [
                    'data' => [
                        'attributes' => [
                            'username' => 'ab', // Too short (min is 3)
                            'nickname' => 'Test User',
                            'email' => 'test@example.com',
                            'password' => 'secure_password_123',
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode());
    }

    #[Test]
    #[DataProvider('blankUsernames')]
    public function blank_username_is_rejected_when_randomization_enabled(string $username)
    {
        $response = $this->send(
            $this->request('POST', '/api/users', [
                'json' => [
                    'data' => [
                        'attributes' => [
                            'username' => $username,
                            'nickname' => 'Test User',
                            'email' => 'test@example.com',
                            'password' => 'secure_password_123',
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(User::query()->where('email', 'test@example.com')->first());
    }

    public static function blankUsernames(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
        ];
    }

    #[Test]
    public function username_from_the_registration_token_wins_over_a_random_one()
    {
        $response = $this->registerWithToken(['username' => 'provided', 'email' => 'provided@example.com']);

        $body = $response->getBody()->getContents();

        $this->assertEquals(201, $response->getStatusCode(), $body);
        $this->assertEquals('provided', User::find(json_decode($body, true)['data']['id'])->username);
    }

    #[Test]
    public function username_is_random_when_the_registration_token_has_none()
    {
        $response = $this->registerWithToken(['email' => 'provided@example.com']);

        $body = $response->getBody()->getContents();

        $this->assertEquals(201, $response->getStatusCode(), $body);
        $this->assertMatchesRegularExpression('/^user_[a-f0-9]{8}$/', User::find(json_decode($body, true)['data']['id'])->username);
    }

    private function registerWithToken(array $provided): ResponseInterface
    {
        // The token is saved through the app's database connection.
        $this->app();

        $token = RegistrationToken::generate('facebook', '1234', $provided, []);
        $token->save();

        return $this->send(
            $this->request('POST', '/api/users', [
                'json' => [
                    'data' => [
                        'attributes' => [
                            'token' => $token->token,
                        ],
                    ],
                ],
            ])
        );
    }
}
