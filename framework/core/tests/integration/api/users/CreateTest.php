<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\users;

use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Locale\LocaleManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\AvatarUploader;
use Flarum\User\Event\RegisteringFromProvider;
use Flarum\User\Event\Saving;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use Illuminate\Contracts\Filesystem\Factory;
use Intervention\Image\ImageManager;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

class CreateTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->setting('mail_driver', 'log');
    }

    #[Test]
    public function cannot_create_user_without_data()
    {
        $response = $this->send(
            $this->request(
                'POST',
                '/api/users',
                [
                    'json' => ['data' => [
                        'type' => 'users',
                        'attributes' => [],
                    ]],
                ]
            )->withAttribute('bypassCsrfToken', true)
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

    public static function blankPasswords(): array
    {
        return [
            'empty string' => [''],
            'whitespace' => ['   '],
        ];
    }

    #[Test]
    #[DataProvider('blankPasswords')]
    public function cannot_create_user_with_a_token_and_a_blank_password(string $password)
    {
        $this->app();

        $token = RegistrationToken::generate('flarum', '1', ['email' => 'test@machine.local'], []);
        $token->saveOrFail();

        $response = $this->send(
            $this->request('POST', '/api/users', [
                'json' => ['data' => ['attributes' => [
                    'username' => 'test',
                    'password' => $password,
                    'token' => $token->token,
                ]]],
            ])->withAttribute('bypassCsrfToken', true)
        );

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertEquals(['/data/attributes/password'], array_column(array_column(json_decode($body, true)['errors'], 'source'), 'pointer'));
        $this->assertNull(User::where('username', 'test')->first());
    }

    #[Test]
    #[DataProvider('blankPasswords')]
    public function a_blank_password_without_a_token_is_reported_as_required(string $password)
    {
        $response = $this->send(
            $this->request('POST', '/api/users', [
                'json' => ['data' => ['attributes' => [
                    'username' => 'test',
                    'password' => $password,
                    'email' => 'test@machine.local',
                ]]],
            ])->withAttribute('bypassCsrfToken', true)
        );

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertEquals(['The password field is required.'], array_column(json_decode($body, true)['errors'], 'detail'));
    }

    #[Test]
    public function can_create_user()
    {
        $response = $this->send(
            $this->request(
                'POST',
                '/api/users',
                [
                    'json' => [
                        'data' => [
                            'attributes' => [
                                'username' => 'test',
                                'password' => 'too-obscure',
                                'email' => 'test@machine.local',
                            ],
                        ]
                    ],
                ]
            )->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        /** @var User $user */
        $user = User::where('username', 'test')->firstOrFail();

        $this->assertEquals(0, $user->is_email_confirmed);
        $this->assertEquals('test', $user->username);
        $this->assertEquals('test@machine.local', $user->email);
    }

    private function signUpWith(array $attributes): ResponseInterface
    {
        return $this->send(
            $this->request('POST', '/api/users', [
                'json' => ['data' => ['type' => 'users', 'attributes' => $attributes]],
            ])->withAttribute('bypassCsrfToken', true)
        );
    }

    #[Test]
    public function signing_up_with_an_unknown_token_is_refused_whatever_its_value()
    {
        foreach (['unknown', '0'] as $token) {
            $response = $this->signUpWith(['token' => $token, 'username' => 'test', 'email' => 'test@machine.local']);
            $body = (string) $response->getBody();

            $this->assertEquals(403, $response->getStatusCode(), $body);
            $this->assertEquals('invalid_confirmation_token', json_decode($body, true)['errors'][0]['code']);
            $this->assertFalse(User::where('email', 'test@machine.local')->exists());
        }
    }

    #[Test]
    public function signing_up_with_a_blank_token_requires_the_other_fields()
    {
        $response = $this->signUpWith(['token' => '   ']);
        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertEquals([
            '/data/attributes/username',
            '/data/attributes/email',
            '/data/attributes/password',
        ], array_column(array_column(json_decode($body, true)['errors'], 'source'), 'pointer'));
    }

    #[Test]
    public function can_create_user_with_an_empty_token_and_the_other_fields()
    {
        $response = $this->signUpWith(['token' => '', 'username' => 'test', 'password' => 'too-obscure', 'email' => 'test@machine.local']);

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function cannot_create_user_with_a_line_break_after_the_username()
    {
        $response = $this->signUpWith(['username' => "test\n", 'password' => 'too-obscure', 'email' => 'test@machine.local']);
        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertEquals('/data/attributes/username', json_decode($body, true)['errors'][0]['source']['pointer']);
        $this->assertFalse(User::where('email', 'test@machine.local')->exists());
    }

    #[Test]
    public function admins_can_create_activated_users()
    {
        $response = $this->send(
            $this->request(
                'POST',
                '/api/users',
                [
                    'authenticatedAs' => 1,
                    'json' => [
                        'data' => [
                            'attributes' => [
                                'username' => 'test',
                                'password' => 'too-obscure',
                                'email' => 'test@machine.local',
                                'isEmailConfirmed' => 1,
                            ],
                        ]
                    ],
                ]
            )
        );

        $this->assertEquals(201, $response->getStatusCode());

        /** @var User $user */
        $user = User::where('username', 'test')->firstOrFail();

        $this->assertEquals(1, $user->is_email_confirmed);
    }

    #[Test]
    public function admin_can_create_user_with_longest_valid_email()
    {
        $localPart = str_repeat('a', 64);
        $domain = str_repeat('a', 61).'.'.str_repeat('a', 60).'.'.str_repeat('a', 60).'.local';
        $email = $localPart.'@'.$domain;

        $response = $this->send(
            $this->request(
                'POST',
                '/api/users',
                [
                    'authenticatedAs' => 1,
                    'json' => [
                        'data' => [
                            'attributes' => [
                                'username' => 'test',
                                'password' => 'too-obscure',
                                'email' => $email,
                            ],
                        ]
                    ],
                ]
            )
        );

        $this->assertEquals(201, $response->getStatusCode());

        /** @var User $user */
        $user = User::where('username', 'test')->firstOrFail();

        $this->assertEquals($email, $user->email);
    }

    #[Test]
    public function admin_cannot_create_user_with_invalid_email_length()
    {
        $email = str_repeat('a', 65).'@'.str_repeat('a', 256).'.local';

        $response = $this->send(
            $this->request(
                'POST',
                '/api/users',
                [
                    'authenticatedAs' => 1,
                    'json' => [
                        'data' => [
                            'attributes' => [
                                'username' => 'test',
                                'password' => 'too-obscure',
                                'email' => $email,
                            ],
                        ]
                    ],
                ]
            )
        );

        $this->assertEquals(422, $response->getStatusCode());
    }

    #[Test]
    public function disabling_sign_up_prevents_user_creation()
    {
        /** @var SettingsRepositoryInterface $settings */
        $settings = $this->app()->getContainer()->make(SettingsRepositoryInterface::class);
        $settings->set('allow_sign_up', false);

        $response = $this->send(
            $this->request(
                'POST',
                '/api/users',
                [
                    'json' => [
                        'data' => [
                            'attributes' => [
                                'username' => 'test',
                                'password' => 'too-obscure',
                                'email' => 'test@machine.local',
                            ],
                        ]
                    ],
                ]
            )->withAttribute('bypassCsrfToken', true)
        );
        $this->assertEquals(403, $response->getStatusCode());

        $settings->set('allow_sign_up', true);
    }

    public static function invalidAvatarUrlProvider(): array
    {
        $invalid = 'Provided avatar URL must be a valid URI.';
        $blockedAddress = 'Provided avatar URL must not point at a loopback, link-local or reserved address.';

        return [
            'relative path' => ['../image.png', $invalid],
            'bare filename' => ['image.png', $invalid],
            'empty string' => ['', $invalid],
            'ipv4 loopback literal' => ['https://127.0.0.1/image.png', $blockedAddress],
            'ipv6 loopback literal' => ['https://[::1]/image.png', $blockedAddress],
            'cloud metadata literal' => ['https://169.254.169.254/image.png', $blockedAddress],
            'ipv4-mapped loopback literal' => ['http://[::ffff:127.0.0.1]/image.png', $blockedAddress],
            'loopback literal behind userinfo' => ['https://user:pw@127.0.0.1/image.png', $blockedAddress],
            'file scheme' => ['file://localhost/etc/passwd', 'Scheme provided was file.'],
            'ftp scheme' => ['ftp://localhost/image.png', 'Scheme provided was ftp.'],
            'gopher scheme' => ['gopher://localhost/_stats', 'Scheme provided was gopher.'],
        ];
    }

    #[Test]
    #[DataProvider('invalidAvatarUrlProvider')]
    public function invalid_avatar_uri_does_not_block_sign_up(string $avatarUrl, string $expectedError)
    {
        $this->app()->getContainer()->make(LoggerInterface::class)->pushHandler($log = new TestHandler);

        $regToken = RegistrationToken::generate('flarum', '1', [
            'username' => 'test',
            'email' => 'test@machine.local',
            'is_email_confirmed' => 1,
            'avatar_url' => $avatarUrl,
        ], []);
        $regToken->saveOrFail();

        $response = $this->send(
            $this->request(
                'POST',
                '/api/users',
                [
                    'json' => [
                        'data' => [
                            'attributes' => [
                                'token' => $regToken->token,
                            ],
                        ]
                    ],
                ]
            )->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $user = User::where('username', 'test')->firstOrFail();
        $this->assertNull($user->getRawOriginal('avatar_url'));
        $this->assertTrue($log->hasWarningThatContains($expectedError));
    }

    public static function invalidHiDpiAvatarUrlProvider(): array
    {
        return [
            '2x with ftp scheme' => ['avatar_url_2x', 'ftp://localhost/image@2x.png'],
            '2x with loopback literal' => ['avatar_url_2x', 'https://127.0.0.1/image@2x.png'],
            '3x with gopher scheme' => ['avatar_url_3x', 'gopher://localhost/_stats'],
            '3x with metadata literal' => ['avatar_url_3x', 'https://169.254.169.254/image@3x.png'],
        ];
    }

    #[Test]
    #[DataProvider('invalidHiDpiAvatarUrlProvider')]
    public function invalid_hidpi_avatar_uri_does_not_block_sign_up(string $attribute, string $avatarUrl)
    {
        $this->app();

        $regToken = RegistrationToken::generate('flarum', '1', [
            'username' => 'test',
            'email' => 'test@machine.local',
            'is_email_confirmed' => 1,
            'avatar_url' => 'https://localhost/image.png',
            $attribute => $avatarUrl,
        ], []);
        $regToken->saveOrFail();

        $response = $this->send(
            $this->request(
                'POST',
                '/api/users',
                [
                    'json' => [
                        'data' => [
                            'attributes' => [
                                'token' => $regToken->token,
                            ],
                        ]
                    ],
                ]
            )->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function creates_user_without_avatar_when_avatar_host_is_not_allowed()
    {
        $this->app();

        $regToken = RegistrationToken::generate('flarum', '1', [
            'username' => 'test',
            'email' => 'test@machine.local',
            'is_email_confirmed' => 1,
            'avatar_url' => 'https://localhost/image.png',
        ], []);
        $regToken->saveOrFail();

        $response = $this->send(
            $this->request(
                'POST',
                '/api/users',
                [
                    'json' => [
                        'data' => [
                            'attributes' => [
                                'token' => $regToken->token,
                            ],
                        ]
                    ],
                ]
            )->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $user = User::where('username', 'test')->firstOrFail();
        $this->assertNull($user->getRawOriginal('avatar_url'));
    }

    #[Test]
    public function can_create_user_with_valid_avatar_uri()
    {
        // Boot app
        $this->app();

        $regTokens = [];

        // Add registration tokens that should work fine
        $regTokens[] = RegistrationToken::generate('flarum', '1', [
            'username' => 'test1',
            'email' => 'test1@machine.local',
            'is_email_confirmed' => 1,
            'avatar_url' => 'https://raw.githubusercontent.com/flarum/framework/main/framework/core/tests/fixtures/assets/avatar.png'
        ], []);

        $regTokens[] = RegistrationToken::generate('flarum', '2', [
            'username' => 'test2',
            'email' => 'test2@machine.local',
            'is_email_confirmed' => 1,
            'avatar_url' => 'https://raw.githubusercontent.com/flarum/framework/main/framework/core/tests/fixtures/assets/avatar.jpg'
        ], []);

        $regTokens[] = RegistrationToken::generate('flarum', '3', [
            'username' => 'test3',
            'email' => 'test3@machine.local',
            'is_email_confirmed' => 1,
            'avatar_url' => 'https://raw.githubusercontent.com/flarum/framework/main/framework/core/tests/fixtures/assets/avatar.gif'
        ], []);

        $regTokens[] = RegistrationToken::generate('flarum', '4', [
            'username' => 'test4',
            'email' => 'test4@machine.local',
            'is_email_confirmed' => 1,
            'avatar_url' => 'http://raw.githubusercontent.com/flarum/framework/main/framework/core/tests/fixtures/assets/avatar.png'
        ], []);

        /**
         * Test each reg token.
         *
         * @var RegistrationToken $regToken
         */
        foreach ($regTokens as $regToken) {
            $regToken->saveOrFail();

            // Call the registration endpoint
            $response = $this->send(
                $this->request(
                    'POST',
                    '/api/users',
                    [
                        'json' => [
                            'data' => [
                                'attributes' => [
                                    'token' => $regToken->token,
                                ],
                            ]
                        ],
                    ]
                )->withAttribute('bypassCsrfToken', true)
            );

            $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

            $user = User::where('username', $regToken->user_attributes['username'])->firstOrFail();

            $this->assertEquals($regToken->user_attributes['is_email_confirmed'], $user->is_email_confirmed);
            $this->assertEquals($regToken->user_attributes['username'], $user->username);
            $this->assertEquals($regToken->user_attributes['email'], $user->email);
        }
    }

    #[Test]
    public function registering_records_the_locale_the_visitor_chose()
    {
        $this->app()->getContainer()->make(LocaleManager::class)->addLocale('de', 'Deutsch');

        $response = $this->send(
            $this->request('POST', '/api/users', [
                'json' => ['data' => [
                    'type' => 'users',
                    'attributes' => [
                        'username' => 'wilhelm',
                        'password' => 'too-obscure',
                        'email' => 'wilhelm@machine.local',
                    ],
                ]],
            ])->withCookieParams(['locale' => 'de'])
                ->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $user = User::where('username', 'wilhelm')->firstOrFail();

        $this->assertEquals('de', $user->getPreference('locale'));
    }

    #[Test]
    public function registering_ignores_a_locale_the_forum_does_not_have()
    {
        $response = $this->send(
            $this->request('POST', '/api/users', [
                'json' => ['data' => [
                    'type' => 'users',
                    'attributes' => [
                        'username' => 'ronald',
                        'password' => 'too-obscure',
                        'email' => 'ronald@machine.local',
                    ],
                ]],
            ])->withCookieParams(['locale' => 'not-a-locale'])
                ->withAttribute('bypassCsrfToken', true)
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $user = User::where('username', 'ronald')->firstOrFail();

        $this->assertNull($user->getPreference('locale'));
    }

    private function register(string $username, array $attributes = []): ResponseInterface
    {
        return $this->send(
            $this->request('POST', '/api/users', [
                'json' => ['data' => [
                    'type' => 'users',
                    'attributes' => [
                        'username' => $username,
                        'password' => 'too-obscure',
                        'email' => "$username@machine.local",
                    ] + $attributes,
                ]],
            ])->withAttribute('bypassCsrfToken', true)
        );
    }

    private function registerWithToken(array $userAttributes, array $attributes = []): ResponseInterface
    {
        $this->app();

        $token = RegistrationToken::generate('flarum', '1', $userAttributes, []);
        $token->saveOrFail();

        return $this->send(
            $this->request('POST', '/api/users', [
                'json' => ['data' => [
                    'type' => 'users',
                    'attributes' => $attributes + ['token' => $token->token],
                ]],
            ])->withAttribute('bypassCsrfToken', true)
        );
    }

    private function assertUsernameRequired(string $body): void
    {
        $this->assertRefusedBecause('The username field is required.', 'username', $body);
    }

    private function assertRefusedBecause(string $reason, string $attribute, string $body): void
    {
        $this->assertEquals([[
            'status' => '422',
            'code' => 'validation_error',
            'detail' => $reason,
            'source' => ['pointer' => "/data/attributes/$attribute"],
        ]], json_decode($body, true)['errors'] ?? null, $body);
    }

    public static function blankValueProvider(): array
    {
        return [
            'empty' => [''],
            'spaces' => ['   '],
            'other whitespace' => ["\t\n "],
        ];
    }

    #[Test]
    #[DataProvider('blankValueProvider')]
    public function cannot_register_with_a_token_and_a_blank_username(string $username)
    {
        $response = $this->registerWithToken(['email' => 'blank@machine.local'], ['username' => $username]);

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertUsernameRequired($body);
        $this->assertNull(User::where('email', 'blank@machine.local')->first());
    }

    #[Test]
    #[DataProvider('blankValueProvider')]
    public function cannot_register_with_a_blank_username_from_the_provider(string $username)
    {
        $response = $this->registerWithToken(['username' => $username, 'email' => 'blank@machine.local'], []);

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertUsernameRequired($body);
        $this->assertNull(User::where('email', 'blank@machine.local')->first());
    }

    public static function registrationEventProvider(): array
    {
        return [
            'RegisteringFromProvider' => [RegisteringFromProvider::class],
            'Saving' => [Saving::class],
        ];
    }

    #[Test]
    #[DataProvider('registrationEventProvider')]
    public function a_listener_can_supply_the_username_when_registering_with_a_token(string $event)
    {
        $this->extend(
            (new Extend\Event)->listen($event, function (RegisteringFromProvider|Saving $event): void {
                $event->user->username = 'listener';
            })
        );

        $response = $this->registerWithToken(['email' => 'listener@machine.local'], []);

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('listener', User::where('email', 'listener@machine.local')->firstOrFail()->username);
    }

    #[Test]
    public function a_blank_username_leaves_no_avatar_files_behind()
    {
        // Stands in for the provider's avatar, which would need the network.
        $path = null;

        $this->extend(
            (new Extend\Event)->listen(RegisteringFromProvider::class, function (RegisteringFromProvider $event) use (&$path): void {
                $container = $this->app()->getContainer();
                $image = $container->make(ImageManager::class)->create(300, 300);

                $container->make(AvatarUploader::class)->upload($event->user, $image);
                $path = $event->user->getAttributes()['avatar_url'];

                $this->assertTrue($container->make(Factory::class)->disk('flarum-avatars')->exists($path));
            })
        );

        $response = $this->registerWithToken(['email' => 'blank@machine.local'], ['username' => '']);

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNotNull($path);

        $disk = $this->app()->getContainer()->make(Factory::class)->disk('flarum-avatars');

        foreach (['', '@2x', '@3x'] as $suffix) {
            $this->assertFalse($disk->exists(str_replace('.webp', "$suffix.webp", $path)));
        }
    }

    #[Test]
    public function a_visitor_can_correct_a_blank_username_with_the_same_token()
    {
        $this->app();

        $token = RegistrationToken::generate('flarum', '1', ['email' => 'retry@machine.local'], []);
        $token->saveOrFail();

        foreach (['' => 422, 'retry' => 201] as $username => $status) {
            $response = $this->send(
                $this->request('POST', '/api/users', [
                    'json' => ['data' => [
                        'type' => 'users',
                        'attributes' => ['username' => $username, 'token' => $token->token],
                    ]],
                ])->withAttribute('bypassCsrfToken', true)
            );

            $this->assertEquals($status, $response->getStatusCode(), (string) $response->getBody());
        }

        $this->assertEquals('retry', User::where('email', 'retry@machine.local')->firstOrFail()->username);
    }

    #[Test]
    #[DataProvider('blankValueProvider')]
    public function a_username_from_the_provider_is_used_over_a_blank_one(string $username)
    {
        $response = $this->registerWithToken(
            ['username' => 'provided', 'email' => 'provided@machine.local'],
            ['username' => $username]
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('provided', User::where('email', 'provided@machine.local')->firstOrFail()->username);
    }

    #[Test]
    public function registering_with_a_token_needs_a_username_from_the_visitor_or_the_provider()
    {
        $response = $this->registerWithToken(['email' => 'missing@machine.local'], []);

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertUsernameRequired($body);
        $this->assertNull(User::where('email', 'missing@machine.local')->first());
    }

    public static function unusableProviderUsernameProvider(): array
    {
        return [
            'taken' => ['admin', 'The username has already been taken.'],
            'invalid characters' => ['a b!', 'The username may only contain letters, numbers, and dashes. With at least one letter.'],
            'only digits' => ['1234567', 'The username may only contain letters, numbers, and dashes. With at least one letter.'],
            'too short' => ['ab', 'The username field must be at least 3 characters.'],
            'too long' => [str_repeat('a', 31), 'The username field must not be greater than 30 characters.'],
            'blank' => ['', 'The username field is required.'],
        ];
    }

    #[Test]
    #[DataProvider('unusableProviderUsernameProvider')]
    public function an_unusable_username_from_the_provider_is_refused_when_none_is_submitted(string $username, string $reason)
    {
        $response = $this->registerWithToken(['username' => $username, 'email' => 'new@machine.local']);

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertRefusedBecause($reason, 'username', $body);
        $this->assertNull(User::where('email', 'new@machine.local')->first());
    }

    public static function replaceableProviderUsernameProvider(): array
    {
        return array_map(fn (array $case): array => [$case[0]], self::unusableProviderUsernameProvider());
    }

    #[Test]
    #[DataProvider('replaceableProviderUsernameProvider')]
    public function a_submitted_username_replaces_an_unusable_one_from_the_provider(string $username)
    {
        $response = $this->registerWithToken(
            ['username' => $username, 'email' => 'new@machine.local'],
            ['username' => 'chosen']
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('chosen', User::where('email', 'new@machine.local')->firstOrFail()->username);
    }

    #[Test]
    public function a_usable_username_from_the_provider_is_used_over_the_submitted_one()
    {
        $response = $this->registerWithToken(
            ['username' => 'provided', 'email' => 'new@machine.local'],
            ['username' => 'chosen']
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('provided', User::where('email', 'new@machine.local')->firstOrFail()->username);
    }

    #[Test]
    #[DataProvider('submittedEmailProvider')]
    public function an_email_from_the_provider_that_is_taken_is_refused(array $submitted)
    {
        $response = $this->registerWithToken(
            ['username' => 'provided', 'email' => 'admin@machine.local'],
            $submitted
        );

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertRefusedBecause('The email has already been taken.', 'email', $body);
        $this->assertNull(User::where('username', 'provided')->first());
    }

    #[Test]
    #[DataProvider('registrationEventProvider')]
    public function a_listener_can_correct_an_unusable_username_from_the_provider(string $event)
    {
        $this->extend(
            (new Extend\Event)->listen($event, function (RegisteringFromProvider|Saving $event): void {
                $event->user->username = str_replace([' ', '!'], '', $event->user->username).'.fixed';
            })
        );

        $response = $this->registerWithToken(['username' => 'a b!', 'email' => 'new@machine.local']);

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('ab.fixed', User::where('email', 'new@machine.local')->firstOrFail()->username);
    }

    #[Test]
    #[DataProvider('registrationEventProvider')]
    public function a_taken_username_from_a_listener_is_refused(string $event)
    {
        $this->extend(
            (new Extend\Event)->listen($event, function (RegisteringFromProvider|Saving $event): void {
                $event->user->username = 'admin';
            })
        );

        $response = $this->registerWithToken(['username' => 'ad min', 'email' => 'new@machine.local']);

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertRefusedBecause('The username has already been taken.', 'username', $body);
    }

    #[Test]
    #[DataProvider('registrationEventProvider')]
    public function a_taken_email_from_a_listener_is_refused(string $event)
    {
        $this->extend(
            (new Extend\Event)->listen($event, function (RegisteringFromProvider|Saving $event): void {
                $event->user->email = 'admin@machine.local';
            })
        );

        $response = $this->registerWithToken(['username' => 'provided']);

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertRefusedBecause('The email has already been taken.', 'email', $body);
    }

    #[Test]
    public function the_reason_a_username_from_the_provider_is_refused_names_the_field_in_the_visitors_language()
    {
        $this->extend(new Extend\Locales(dirname(__DIR__, 3).'/fixtures/validation-locales'));

        $body = (string) $this->registerWithToken(['username' => '', 'email' => 'new@machine.local'])->getBody();

        $this->assertRefusedBecause('The Benutzername field is required.', 'username', $body);
    }

    #[Test]
    public function a_blank_submitted_username_is_required_when_the_one_from_the_provider_is_unusable()
    {
        $response = $this->registerWithToken(
            ['username' => 'admin', 'email' => 'new@machine.local'],
            ['username' => '']
        );

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertRefusedBecause('The username field is required.', 'username', $body);
    }

    #[Test]
    public function a_blank_username_from_the_provider_is_unusable_whatever_rules_an_extension_sets()
    {
        $this->extend(
            (new Extend\ApiResource(UserResource::class))
                ->field('username', fn (Schema\Str $field) => $field->rules(['regex:/^[a-z.]+$/'], true))
        );

        $response = $this->registerWithToken(
            ['username' => '', 'email' => 'new@machine.local'],
            ['username' => 'jane.doe']
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('jane.doe', User::where('email', 'new@machine.local')->firstOrFail()->username);
    }

    #[Test]
    public function a_username_from_the_provider_follows_the_rules_an_extension_sets()
    {
        $this->extend(
            (new Extend\ApiResource(UserResource::class))
                ->field('username', fn (Schema\Str $field) => $field->rules(['regex:/^[a-z.]+$/'], true))
        );

        $response = $this->registerWithToken(
            ['username' => 'jane.doe', 'email' => 'new@machine.local'],
            ['username' => 'chosen']
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('jane.doe', User::where('email', 'new@machine.local')->firstOrFail()->username);
    }

    public static function submittedEmailProvider(): array
    {
        return [
            'none submitted' => [[]],
            'another submitted' => [['email' => 'other@machine.local']],
        ];
    }

    private function assertNobodyRegistered(): void
    {
        $this->assertNull(User::where('username', 'someone')->orWhere('email', '')->first());
        $this->assertEquals(1, RegistrationToken::query()->count());
    }

    #[Test]
    #[DataProvider('blankValueProvider')]
    public function cannot_register_with_a_token_and_a_blank_email(string $email)
    {
        $response = $this->registerWithToken(['username' => 'someone'], ['email' => $email]);

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertRefusedBecause('The email field is required.', 'email', $body);
        $this->assertNobodyRegistered();
    }

    #[Test]
    #[DataProvider('blankValueProvider')]
    public function cannot_register_with_a_blank_email_from_the_provider(string $email)
    {
        $response = $this->registerWithToken(
            ['username' => 'someone', 'email' => $email],
            ['email' => 'someone@machine.local']
        );

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertRefusedBecause('The email field is required.', 'email', $body);
        $this->assertNobodyRegistered();
    }

    #[Test]
    public function registering_with_a_token_needs_an_email_from_the_visitor_or_the_provider()
    {
        $response = $this->registerWithToken(['username' => 'someone'], []);

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertRefusedBecause('The email field is required.', 'email', $body);
        $this->assertNobodyRegistered();
    }

    #[Test]
    public function a_blank_username_and_email_are_reported_together()
    {
        $response = $this->registerWithToken([], ['username' => '', 'email' => '']);

        $body = (string) $response->getBody();

        $this->assertEquals(422, $response->getStatusCode(), $body);
        $this->assertEquals(
            ['The username field is required.', 'The email field is required.'],
            array_column(json_decode($body, true)['errors'], 'detail'),
            $body
        );
        $this->assertNobodyRegistered();
    }

    #[Test]
    #[DataProvider('registrationEventProvider')]
    public function a_listener_can_supply_the_email_when_registering_with_a_token(string $event)
    {
        $this->extend(
            (new Extend\Event)->listen($event, function (RegisteringFromProvider|Saving $event): void {
                $event->user->email = 'listener@machine.local';
            })
        );

        $response = $this->registerWithToken(['username' => 'listener'], []);

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('listener@machine.local', User::where('username', 'listener')->firstOrFail()->email);
    }

    #[Test]
    public function an_email_from_the_provider_is_used_over_a_blank_one()
    {
        $response = $this->registerWithToken(
            ['username' => 'provided', 'email' => 'provided@machine.local'],
            ['email' => '']
        );

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals('provided@machine.local', User::where('username', 'provided')->firstOrFail()->email);
    }

    #[Test]
    public function a_visitor_can_correct_a_blank_email_with_the_same_token()
    {
        $this->app();

        $token = RegistrationToken::generate('flarum', '1', ['username' => 'retry'], []);
        $token->saveOrFail();

        foreach (['' => 422, 'retry@machine.local' => 201] as $email => $status) {
            $response = $this->send(
                $this->request('POST', '/api/users', [
                    'json' => ['data' => [
                        'type' => 'users',
                        'attributes' => ['email' => $email, 'token' => $token->token],
                    ]],
                ])->withAttribute('bypassCsrfToken', true)
            );

            $this->assertEquals($status, $response->getStatusCode(), (string) $response->getBody());
        }

        $user = User::where('email', 'retry@machine.local')->firstOrFail();

        $this->assertEquals('retry', $user->username);
        $this->assertFalse($user->is_email_confirmed);
    }

    #[Test]
    public function registering_records_the_colour_scheme_the_visitor_chose()
    {
        $response = $this->register('clara', ['colorScheme' => 'light-hc']);

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $user = User::where('username', 'clara')->firstOrFail();

        $this->assertEquals('light-hc', $user->getPreference('colorScheme'));
        $this->assertArrayNotHasKey('colorScheme', json_decode($response->getBody(), true)['data']['attributes']);
    }

    #[Test]
    public function registering_without_a_colour_scheme_keeps_the_default()
    {
        $this->register('dora');

        $this->assertEquals('auto', User::where('username', 'dora')->firstOrFail()->getPreference('colorScheme'));
    }

    #[Test]
    public function registering_rejects_a_colour_scheme_that_is_not_a_scheme_name()
    {
        $response = $this->register('eric', ['colorScheme' => '"><script>alert(1)</script>']);

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(User::where('username', 'eric')->first());
    }

    #[Test]
    public function the_colour_scheme_cannot_be_changed_this_way_after_sign_up()
    {
        $this->register('fiona', ['colorScheme' => 'light']);

        $user = User::where('username', 'fiona')->firstOrFail();

        $this->send(
            $this->request('PATCH', "/api/users/$user->id", [
                'authenticatedAs' => 1,
                'json' => ['data' => [
                    'type' => 'users',
                    'id' => (string) $user->id,
                    'attributes' => ['colorScheme' => 'dark'],
                ]],
            ])
        );

        $this->assertEquals('light', $user->fresh()->getPreference('colorScheme'));
    }
}
