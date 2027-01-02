<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum\Auth;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Forum\Auth\ResponseFactory;
use Flarum\Http\AccessToken;
use Flarum\Http\Rememberer;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\EmailToken;
use Flarum\User\Event\Activated;
use Flarum\User\Event\CredentialsRevoked;
use Flarum\User\Event\PasswordChanged;
use Flarum\User\LoginProvider;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Laminas\Diactoros\Response\RedirectResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class ResponseFactoryTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            'login_providers' => [
                [
                    'id' => 1,
                    'user_id' => 2,
                    'provider' => 'github',
                    'identifier' => 'gh-user-existing',
                    'created_at' => '2024-01-01 00:00:00',
                ],
            ],
        ]);
    }

    private function unconfirmedUser(): array
    {
        return ['id' => 3, 'username' => 'squatter', 'email' => 'victim@example.com', 'is_email_confirmed' => 0] + $this->normalUser();
    }

    private function squatterSession(): array
    {
        return ['id' => 10, 'token' => 'squatter-session', 'user_id' => 3, 'last_activity_at' => Carbon::parse('2024-01-01 00:00:00'), 'type' => 'session_remember'];
    }

    private function factory(): ResponseFactory
    {
        return $this->app()->getContainer()->make(ResponseFactory::class);
    }

    // -------------------------------------------------------------------------
    // Existing provider link → logged-in redirect
    // -------------------------------------------------------------------------

    #[Test]
    public function existing_provider_link_returns_redirect_with_remember_cookie(): void
    {
        $response = $this->factory()->make(
            'github',
            'gh-user-existing',
            fn ($reg): null => null,
            '/d/42-some-discussion'
        );

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertEquals('/d/42-some-discussion', $response->getHeaderLine('Location'));
        $this->assertNotEmpty($response->getHeaderLine('Set-Cookie'));
        $this->assertStringContainsString('remember=', $response->getHeaderLine('Set-Cookie'));
    }

    #[Test]
    public function existing_provider_link_redirects_to_slash_when_no_returnTo(): void
    {
        $response = $this->factory()->make(
            'github',
            'gh-user-existing',
            fn ($reg): null => null
        );

        $this->assertEquals('/', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function existing_provider_link_does_not_append_flarum_linked(): void
    {
        // A returning user who already had the provider linked should get a clean
        // redirect with no _flarum_linked param — the modal is only for first-time links.
        $response = $this->factory()->make(
            'github',
            'gh-user-existing',
            fn ($reg): null => null,
            '/settings'
        );

        $this->assertStringNotContainsString('_flarum_linked', $response->getHeaderLine('Location'));
    }

    // -------------------------------------------------------------------------
    // Email match → auto-link + logged-in redirect
    // -------------------------------------------------------------------------

    #[Test]
    public function email_match_auto_links_provider_and_redirects(): void
    {
        $response = $this->factory()->make(
            'google',
            'google-new-identifier',
            function ($registration): void {
                $registration->provideTrustedEmail('normal@machine.local');
            },
            '/settings'
        );

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertEquals('/settings?_flarum_linked=google', $response->getHeaderLine('Location'));
        $this->assertStringContainsString('remember=', $response->getHeaderLine('Set-Cookie'));

        // LoginProvider record should have been created
        $this->assertTrue(
            LoginProvider::where('provider', 'google')
                ->where('identifier', 'google-new-identifier')
                ->where('user_id', 2)
                ->exists()
        );
    }

    #[Test]
    public function a_trusted_email_claims_an_unconfirmed_account_from_whoever_registered_it(): void
    {
        $this->prepareDatabase([
            User::class => [
                $this->unconfirmedUser(),
            ],
            AccessToken::class => [
                $this->squatterSession(),
            ],
            'login_providers' => [
                ['id' => 10, 'user_id' => 3, 'provider' => 'discord', 'identifier' => 'squatter-discord', 'created_at' => '2024-01-01 00:00:00'],
            ],
            'email_tokens' => [
                ['token' => 'squatter-email-change', 'email' => 'squatter@example.com', 'user_id' => 3, 'created_at' => Carbon::now()],
            ],
            'password_tokens' => [
                ['token' => 'squatter-reset', 'user_id' => 3, 'created_at' => Carbon::now()],
            ],
        ]);

        $response = $this->factory()->make(
            'google',
            'google-victim',
            function ($registration) {
                $registration->provideTrustedEmail('victim@example.com');
            },
            '/'
        );

        $this->assertEquals('/', $response->getHeaderLine('Location'), 'Only an ordinary link leaves the forum password as it was.');
        preg_match('/remember=([^;]+)/', $response->getHeaderLine('Set-Cookie'), $cookie);
        $this->assertSame(3, AccessToken::where('token', urldecode($cookie[1]))->value('user_id'), 'The claimant was logged straight back out.');

        $user = User::findOrFail(3);
        $this->assertTrue($user->is_email_confirmed);
        $this->assertFalse($user->checkPassword('too-obscure'), 'The squatter\'s password still works.');
        $this->assertEquals(['google-victim'], $user->loginProviders()->pluck('identifier')->all());
        $this->assertFalse(AccessToken::where('token', 'squatter-session')->exists(), 'The squatter is still logged in.');
        $this->assertSame(0, $user->emailTokens()->count());
        $this->assertSame(0, $user->passwordTokens()->count());
    }

    /**
     * Confirming an address of their own would make the registrant a full member
     * of the account the owner's provider signs in to.
     */
    #[Test]
    public function a_registrant_cannot_confirm_a_claimed_account_through_an_email_change(): void
    {
        $this->extend((new Extend\Csrf)->exemptRoute('register')->exemptRoute('confirmEmail.submit')->exemptRoute('users.update'));

        $this->send($this->request('POST', '/register', [
            'json' => ['username' => 'squatter', 'email' => 'victim@example.com', 'password' => 'too-obscure'],
        ]));
        $user = User::where('username', 'squatter')->firstOrFail();
        $registrantToken = AccessToken::where('user_id', $user->id)->firstOrFail()->token;

        $changeEmail = function (string $email) use ($user, $registrantToken): int {
            $this->app()->getContainer()->make(RateLimiter::class)->clear("email-change:$user->id");

            return $this->send(
                $this->request('PATCH', "/api/users/$user->id", [
                    'json' => [
                        'data' => ['type' => 'users', 'id' => (string) $user->id, 'attributes' => ['email' => $email]],
                        'meta' => ['password' => 'too-obscure'],
                    ],
                ])->withHeader('Authorization', "Token $registrantToken")
            )->getStatusCode();
        };

        $this->assertEquals(200, $changeEmail('pending@example.com'));
        $pending = EmailToken::where('user_id', $user->id)->where('email', 'pending@example.com')->firstOrFail();

        $this->factory()->make('google', 'google-victim', function ($registration): void {
            $registration->provideTrustedEmail('victim@example.com');
        }, '/');

        $this->assertEquals(403, $this->send($this->request('POST', "/confirm/$pending->token"))->getStatusCode());
        $this->assertEquals(401, $changeEmail('another@example.com'));
        $this->assertEquals(401, $this->send($this->request('POST', '/api/token', [
            'json' => ['identification' => 'victim@example.com', 'password' => 'too-obscure'],
        ]))->getStatusCode());

        $user = User::findOrFail($user->id);
        $this->assertEquals('victim@example.com', $user->email);
        $this->assertTrue($user->is_email_confirmed);
        $this->assertFalse($user->emailTokens()->exists());
    }

    public static function authenticationProvider(): array
    {
        return [
            'token in the header' => [true],
            'session' => [false],
        ];
    }

    #[Test]
    #[DataProvider('authenticationProvider')]
    public function a_registrants_request_that_is_running_does_not_get_the_permissions_of_the_claimed_account(bool $withHeader): void
    {
        $this->extend((new Extend\Csrf)->exemptRoute('register'));

        $registered = $this->send($this->request('POST', '/register', [
            'json' => ['username' => 'squatter', 'email' => 'victim@example.com', 'password' => 'too-obscure'],
        ]));
        $token = AccessToken::where('user_id', User::where('username', 'squatter')->value('id'))->firstOrFail()->token;
        $request = $this->request('GET', '/api', $withHeader ? [] : ['cookiesFrom' => $registered]);

        if ($withHeader) {
            $request = $request->withHeader('Authorization', "Token $token");
        }

        // The owner of the address claims the account once this request has read its token, before it loads the user.
        // The remember cookie's middleware reads the token before the session's does.
        $reads = $withHeader ? 1 : 2;
        $this->database()->listen(function (QueryExecuted $query) use (&$reads, $token): void {
            if (preg_match('/^select .+access_tokens/', $query->sql) && in_array($token, $query->bindings, true) && --$reads === 0) {
                $this->factory()->make('google', 'google-victim', function ($registration): void {
                    $registration->provideTrustedEmail('victim@example.com');
                });
            }
        });

        $forum = json_decode((string) $this->send($request)->getBody(), true)['data']['attributes'];

        $this->assertTrue(User::where('username', 'squatter')->firstOrFail()->is_email_confirmed);
        $this->assertFalse($forum['canStartDiscussion']);
    }

    #[Test]
    public function a_trusted_email_links_a_confirmed_account_without_touching_its_credentials(): void
    {
        $this->prepareDatabase([
            AccessToken::class => [
                ['id' => 10, 'token' => 'normal-session', 'user_id' => 2, 'last_activity_at' => Carbon::parse('2024-01-01 00:00:00'), 'type' => 'session_remember'],
            ],
        ]);

        $this->factory()->make(
            'google',
            'google-normal',
            function ($registration) {
                $registration->provideTrustedEmail('normal@machine.local');
            },
            '/'
        );

        $user = User::findOrFail(2);
        $this->assertTrue($user->checkPassword('too-obscure'));
        $this->assertEqualsCanonicalizing(['gh-user-existing', 'google-normal'], $user->loginProviders()->pluck('identifier')->all());
        $this->assertTrue(AccessToken::where('token', 'normal-session')->exists());
    }

    public static function emailProvider(): array
    {
        return [
            'confirmed account' => ['normal@machine.local', 2, '/?_flarum_linked=google'],
            'unconfirmed account' => ['victim@example.com', 3, '/'],
        ];
    }

    #[Test]
    #[DataProvider('emailProvider')]
    public function two_simultaneous_logins_through_a_new_provider_both_succeed(string $email, int $userId, string $firstLocation): void
    {
        $this->prepareDatabase([User::class => [$this->unconfirmedUser()]]);

        $factory = $this->factory();
        $logIn = fn (): ResponseInterface => $factory->make('google', 'google-new', function ($registration) use ($email): void {
            $registration->provideTrustedEmail($email);
        }, '/');

        $other = null;
        $this->app()->getContainer()->make(Dispatcher::class)->listen('eloquent.retrieved: '.User::class, function () use (&$other, $logIn): void {
            if (! $other) {
                $other = true;
                $other = $logIn();
            }
        });

        $response = $logIn();

        $this->assertStringContainsString('remember=', $other->getHeaderLine('Set-Cookie'));
        $this->assertStringContainsString('remember=', $response->getHeaderLine('Set-Cookie'));
        $this->assertEquals([$firstLocation, '/'], [$other->getHeaderLine('Location'), $response->getHeaderLine('Location')]);
        $this->assertEquals([$userId], LoginProvider::where('provider', 'google')->pluck('user_id')->all());
        $this->assertEquals(2, AccessToken::where('user_id', $userId)->count());
    }

    #[Test]
    public function the_claim_is_announced_after_it_is_committed(): void
    {
        $seen = [];
        $record = function (object $event) use (&$seen) {
            $seen[$event::class] = [
                'transactionLevel' => $event->user->getConnection()->transactionLevel(),
                'squatterTokens' => AccessToken::where('user_id', 3)->count(),
            ];
        };

        $this->extend(
            (new Extend\Event)
                ->listen(PasswordChanged::class, $record)
                ->listen(Activated::class, $record)
                ->listen(CredentialsRevoked::class, $record)
        );

        $this->prepareDatabase([
            User::class => [
                $this->unconfirmedUser(),
            ],
            AccessToken::class => [
                $this->squatterSession(),
            ],
        ]);

        $factory = $this->factory();
        // The test case runs inside a transaction of its own.
        $outside = $this->database()->transactionLevel();

        $factory->make('google', 'google-victim', function ($registration) {
            $registration->provideTrustedEmail('victim@example.com');
        }, '/');

        $this->assertSame([
            CredentialsRevoked::class => ['transactionLevel' => $outside, 'squatterTokens' => 0],
            PasswordChanged::class => ['transactionLevel' => $outside, 'squatterTokens' => 0],
            Activated::class => ['transactionLevel' => $outside, 'squatterTokens' => 0],
        ], $seen);
    }

    #[Test]
    public function a_subclass_constructed_with_only_a_rememberer_still_claims_an_unconfirmed_account(): void
    {
        $this->prepareDatabase([
            User::class => [
                $this->unconfirmedUser(),
            ],
            AccessToken::class => [
                $this->squatterSession(),
            ],
        ]);

        $factory = new class($this->app()->getContainer()->make(Rememberer::class)) extends ResponseFactory {
        };

        $factory->make('google', 'google-victim', function ($registration) {
            $registration->provideTrustedEmail('victim@example.com');
        }, '/');

        $this->assertTrue(User::findOrFail(3)->is_email_confirmed);
        $this->assertFalse(AccessToken::where('token', 'squatter-session')->exists());
    }

    public static function otherMailboxProvider(): array
    {
        return [
            'another address' => ['other@example.com'],
            'accented' => ['kím@example.com'],
            'the Kelvin sign for the k' => ["\u{212A}im@example.com"],
        ];
    }

    #[Test]
    #[DataProvider('otherMailboxProvider')]
    public function an_unconfirmed_account_found_by_something_other_than_the_trusted_email_is_not_linked(string $trustedEmail): void
    {
        $this->prepareDatabase([
            User::class => [
                ['username' => 'kim', 'email' => 'kim@example.com'] + $this->unconfirmedUser(),
            ],
        ]);

        $factory = new class($this->app()->getContainer()->make(Rememberer::class)) extends ResponseFactory {
            protected function findUserToLink(string $provider, string $identifier, array $provided): ?User
            {
                return User::findOrFail(3);
            }
        };

        $response = $factory->make('google', 'google-kim', function ($registration) use ($trustedEmail): void {
            $registration->provideTrustedEmail($trustedEmail);
        }, '/');

        $user = User::findOrFail(3);
        $this->assertFalse($user->is_email_confirmed);
        $this->assertTrue($user->checkPassword('too-obscure'));
        $this->assertSentToSignUpWithoutLinking($response, $user);
    }

    #[Test]
    public function a_confirmed_account_a_subclass_finds_by_something_other_than_the_trusted_email_is_linked(): void
    {
        $factory = new class($this->app()->getContainer()->make(Rememberer::class)) extends ResponseFactory {
            protected function findUserToLink(string $provider, string $identifier, array $provided): ?User
            {
                return User::findOrFail(2);
            }
        };

        $response = $factory->make('google', 'google-normal', function ($registration) {
            $registration->provideTrustedEmail('other@example.com');
        }, '/');

        $this->assertStringContainsString('_flarum_linked=google', $response->getHeaderLine('Location'));
        $this->assertTrue(User::findOrFail(2)->loginProviders()->where('identifier', 'google-normal')->exists());
    }

    #[Test]
    public function an_unconfirmed_account_a_subclass_finds_is_not_linked_when_it_is_confirmed_meanwhile(): void
    {
        $this->prepareDatabase([
            User::class => [
                $this->unconfirmedUser(),
            ],
        ]);

        $factory = new class($this->app()->getContainer()->make(Rememberer::class)) extends ResponseFactory {
            protected function findUserToLink(string $provider, string $identifier, array $provided): ?User
            {
                $user = User::findOrFail(3);

                // Stands in for a concurrent claim by the owner of the address.
                User::query()->whereKey(3)->update(['is_email_confirmed' => true]);

                return $user;
            }
        };

        $response = $factory->make('google', 'google-squatter', function ($registration) {
            $registration->provideTrustedEmail('squatter@example.com');
        }, '/');

        $this->assertSentToSignUpWithoutLinking($response, User::findOrFail(3));
    }

    #[Test]
    public function a_failing_listener_does_not_keep_the_other_events_of_a_claim_from_being_dispatched(): void
    {
        $seen = [];

        $this->extend(
            (new Extend\Event)
                ->listen(CredentialsRevoked::class, fn () => throw new \RuntimeException('Listener failed.'))
                ->listen(PasswordChanged::class, function () use (&$seen) {
                    $seen[] = PasswordChanged::class;
                })
                ->listen(Activated::class, function () use (&$seen) {
                    $seen[] = Activated::class;
                })
        );

        $this->prepareDatabase([
            User::class => [
                $this->unconfirmedUser(),
            ],
        ]);

        $exception = null;

        try {
            $this->factory()->make('google', 'google-victim', function ($registration) {
                $registration->provideTrustedEmail('victim@example.com');
            }, '/');
        } catch (\RuntimeException $exception) {
        }

        $this->assertEquals('Listener failed.', $exception?->getPrevious()?->getMessage());
        $this->assertStringContainsString('users:revoke-credentials 3 --revoke', $exception->getMessage());
        $this->assertEquals([PasswordChanged::class, Activated::class], $seen);
    }

    #[Test]
    public function a_confirmed_user_is_logged_in_outside_a_transaction(): void
    {
        $factory = new class($this->app()->getContainer()->make(Rememberer::class)) extends ResponseFactory {
            public ?int $level = null;

            protected function makeLoggedInResponse(User $user, string $returnTo): ResponseInterface
            {
                $this->level = $user->getConnection()->transactionLevel();

                return parent::makeLoggedInResponse($user, $returnTo);
            }
        };

        $baseline = $this->database()->transactionLevel();
        $factory->make('github', 'gh-user-existing', fn ($registration) => null, '/');

        $this->assertSame($baseline, $factory->level);
    }

    #[Test]
    public function an_account_whose_email_changes_before_it_is_linked_is_not_linked(): void
    {
        $this->prepareDatabase([
            User::class => [
                $this->unconfirmedUser(),
            ],
        ]);

        $factory = $this->factory();

        // Stands in for a concurrent confirmation of another address, once this login has found the account.
        $changed = false;
        $this->app()->getContainer()->make(Dispatcher::class)->listen('eloquent.retrieved: '.User::class, function () use (&$changed) {
            if (! $changed) {
                $changed = true;
                User::query()->whereKey(3)->update(['email' => 'squatter@example.com', 'is_email_confirmed' => true]);
            }
        });

        $response = $factory->make('google', 'google-victim', function ($registration) {
            $registration->provideTrustedEmail('victim@example.com');
        }, '/');

        $this->assertTrue($changed);
        $this->assertSentToSignUpWithoutLinking($response, User::findOrFail(3));
    }

    #[Test]
    public function an_email_that_only_the_database_considers_equal_is_not_linked(): void
    {
        // MySQL and MariaDB ignore accents when comparing, but this is another mailbox.
        $response = $this->factory()->make('google', 'google-other', function ($registration) {
            $registration->provideTrustedEmail('nórmal@machine.local');
        }, '/');

        $this->assertSentToSignUpWithoutLinking($response, User::findOrFail(2));
    }

    private function assertSentToSignUpWithoutLinking(ResponseInterface $response, User $user): void
    {
        $this->assertStringContainsString('_flarum_auth=', $response->getHeaderLine('Location'));
        $this->assertStringNotContainsString('remember=', $response->getHeaderLine('Set-Cookie'));
        $this->assertFalse($user->loginProviders()->where('provider', 'google')->exists());
        $this->assertFalse($user->accessTokens()->exists());
    }

    #[Test]
    public function a_login_through_a_link_revoked_while_it_runs_gets_no_session(): void
    {
        $this->prepareDatabase([
            User::class => [
                $this->unconfirmedUser(),
            ],
            'login_providers' => [
                ['id' => 10, 'user_id' => 3, 'provider' => 'discord', 'identifier' => 'squatter-discord', 'created_at' => '2024-01-01 00:00:00'],
            ],
        ]);

        $factory = $this->factory();

        // The owner of the address claims the account once this login has read the link, before it loads the user.
        $claimed = false;
        $this->app()->getContainer()->make(Dispatcher::class)->listen('eloquent.retrieved: '.LoginProvider::class, function () use (&$claimed, $factory) {
            if (! $claimed) {
                $claimed = true;
                $factory->make('google', 'google-victim', function ($registration) {
                    $registration->provideTrustedEmail('victim@example.com');
                });
            }
        });

        $response = $factory->make('discord', 'squatter-discord', fn ($registration) => null, '/');

        $this->assertTrue($claimed);
        $this->assertStringNotContainsString('remember=', $response->getHeaderLine('Set-Cookie'));
        $this->assertEquals(['google-victim'], LoginProvider::where('user_id', 3)->pluck('identifier')->all());
        $this->assertEquals(1, AccessToken::where('user_id', 3)->count());
    }

    #[Test]
    public function a_vetoed_save_rolls_the_whole_claim_back(): void
    {
        $this->prepareDatabase([
            User::class => [
                $this->unconfirmedUser(),
            ],
            AccessToken::class => [
                $this->squatterSession(),
            ],
        ]);

        $factory = $this->factory();
        $this->app()->getContainer()->make(Dispatcher::class)->listen('eloquent.saving: '.User::class, fn () => false);

        $exception = null;

        try {
            $factory->make('google', 'google-victim', function ($registration) {
                $registration->provideTrustedEmail('victim@example.com');
            }, '/');
        } catch (\RuntimeException $exception) {
        }

        $this->assertEquals('The account could not be saved.', $exception?->getMessage());
        $this->assertTrue(AccessToken::where('token', 'squatter-session')->exists());
        $this->assertFalse(LoginProvider::where('provider', 'google')->exists());
    }

    #[Test]
    public function a_subclass_with_its_own_credentials_property_still_works(): void
    {
        $factory = new class($this->app()->getContainer()->make(Rememberer::class), 'secret') extends ResponseFactory {
            public function __construct(Rememberer $rememberer, protected string $credentials)
            {
                parent::__construct($rememberer);
            }
        };

        $response = $factory->make('google', 'google-normal', function ($registration) {
            $registration->provideTrustedEmail('normal@machine.local');
        }, '/');

        $this->assertStringContainsString('remember=', $response->getHeaderLine('Set-Cookie'));
    }

    #[Test]
    public function the_account_a_subclass_finds_is_the_one_logged_in(): void
    {
        $factory = new class($this->app()->getContainer()->make(Rememberer::class)) extends ResponseFactory {
            public ?User $found = null;
            public ?User $loggedIn = null;

            protected function findUserToLink(string $provider, string $identifier, array $provided): ?User
            {
                return $this->found = User::findOrFail(2);
            }

            protected function makeLoggedInResponse(User $user, string $returnTo): ResponseInterface
            {
                $this->loggedIn = $user;

                return parent::makeLoggedInResponse($user, $returnTo);
            }
        };

        $factory->make('google', 'google-normal', function ($registration) {
            $registration->provideTrustedEmail('normal@machine.local');
        }, '/');

        $this->assertSame($factory->found, $factory->loggedIn);
    }

    #[Test]
    public function a_subclass_can_turn_off_linking_by_email(): void
    {
        $factory = new class($this->app()->getContainer()->make(Rememberer::class)) extends ResponseFactory {
            public array $calls = [];

            protected function findUserToLink(string $provider, string $identifier, array $provided): ?User
            {
                $this->calls[] = [$provider, $identifier, $provided];

                return null;
            }
        };

        $response = $factory->make(
            'google',
            'google-new-identifier',
            function ($registration): void {
                $registration->provideTrustedEmail('normal@machine.local');
            },
            '/settings'
        );

        $this->assertSame([['google', 'google-new-identifier', ['email' => 'normal@machine.local']]], $factory->calls);
        $this->assertStringContainsString('_flarum_auth=', $response->getHeaderLine('Location'));
        $this->assertFalse(LoginProvider::where('provider', 'google')->exists());
    }

    #[Test]
    public function an_existing_provider_link_is_used_before_looking_for_an_account_to_link(): void
    {
        $factory = new class($this->app()->getContainer()->make(Rememberer::class)) extends ResponseFactory {
            protected function findUserToLink(string $provider, string $identifier, array $provided): ?User
            {
                throw new \LogicException('An existing link must not reach the email match.');
            }
        };

        $response = $factory->make('github', 'gh-user-existing', fn ($reg): null => null, '/');

        $this->assertStringContainsString('remember=', $response->getHeaderLine('Set-Cookie'));
    }

    // -------------------------------------------------------------------------
    // New user → registration redirect with _flarum_auth token
    // -------------------------------------------------------------------------

    #[Test]
    public function new_user_returns_redirect_with_flarum_auth_param(): void
    {
        $response = $this->factory()->make(
            'discord',
            'discord-brand-new',
            function ($registration): void {
                $registration->provideTrustedEmail('newuser@example.com');
                $registration->suggestUsername('newuser');
            },
            '/d/42-some-discussion'
        );

        $this->assertInstanceOf(RedirectResponse::class, $response);

        $location = $response->getHeaderLine('Location');
        $this->assertStringStartsWith('/d/42-some-discussion', $location);
        $this->assertStringContainsString('_flarum_auth=', $location);
        $this->assertEmpty($response->getHeaderLine('Set-Cookie'));
    }

    #[Test]
    public function new_user_registration_token_is_persisted(): void
    {
        $this->factory()->make(
            'discord',
            'discord-brand-new-2',
            function ($registration): void {
                $registration->provideTrustedEmail('another@example.com');
            },
            '/'
        );

        $location = $this->factory()->make(
            'discord',
            'discord-brand-new-2',
            function ($registration): void {
                $registration->provideTrustedEmail('another@example.com');
            },
            '/'
        );

        // Each call generates a fresh token — verify it is saved to the DB
        preg_match('/_flarum_auth=([^&]+)/', $location->getHeaderLine('Location'), $m);
        $token = urldecode($m[1]);

        $this->assertNotEmpty(
            RegistrationToken::find($token),
            'RegistrationToken should be persisted in the database'
        );
    }

    #[Test]
    public function new_user_flarum_auth_param_appended_correctly_when_returnTo_has_query(): void
    {
        $response = $this->factory()->make(
            'discord',
            'discord-brand-new-3',
            fn ($reg): null => null,
            '/page?foo=bar'
        );

        $location = $response->getHeaderLine('Location');
        $this->assertStringContainsString('foo=bar', $location);
        $this->assertStringContainsString('&_flarum_auth=', $location);
    }

    #[Test]
    public function suggested_fields_are_stored_in_token_payload(): void
    {
        $response = $this->factory()->make(
            'discord',
            'discord-suggestions',
            function ($registration): void {
                $registration->provideTrustedEmail('frank@example.com');
                $registration->suggestUsername('frank99');
            },
            '/'
        );

        preg_match('/_flarum_auth=([^&]+)/', $response->getHeaderLine('Location'), $m);
        $token = RegistrationToken::find(urldecode($m[1]));

        $this->assertNotNull($token);
        // Provided values land in user_attributes
        $this->assertEquals('frank@example.com', $token->user_attributes['email']);
        // Suggested username stored in payload under 'suggested' key
        $this->assertEquals('frank99', $token->payload['suggested']['username']);
    }

    #[Test]
    public function provider_payload_does_not_replace_suggested_fields(): void
    {
        $response = $this->factory()->make(
            'discord',
            'discord-payload-suggested',
            function ($registration): void {
                $registration->suggestUsername('grace');
                $registration->suggestEmail('grace@example.com');
                $registration->setPayload(['id' => 7, 'suggested' => ['username' => 'someone-else']]);
            },
            '/'
        );

        preg_match('/_flarum_auth=([^&]+)/', $response->getHeaderLine('Location'), $m);
        $token = RegistrationToken::find(urldecode($m[1]));

        $this->assertEquals(
            ['id' => 7, 'suggested' => ['username' => 'grace', 'email' => 'grace@example.com']],
            $token->payload
        );
    }
}
