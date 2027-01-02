<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\console;

use Carbon\Carbon;
use Flarum\Api\ApiKey;
use Flarum\Extend;
use Flarum\Http\AccessToken;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\EmailToken;
use Flarum\User\Event\CredentialsRevoked;
use Flarum\User\Event\PasswordChanged;
use Flarum\User\LoginProvider;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

class RevokeCredentialsCommandTest extends ConsoleTestCase
{
    use RetrievesAuthorizedUsers;

    private const SQUATTED = 10;
    private const CONFIRMED = 11;
    private const REGISTERED_THROUGH_PROVIDER = 12;
    private const NOT_LINKED = 13;

    protected function setUp(): void
    {
        parent::setUp();

        $user = fn (int $id, string $name, int $confirmed): array => [
            'id' => $id,
            'username' => $name,
            'email' => "$name@example.com",
            'is_email_confirmed' => $confirmed,
            'joined_at' => '2026-01-01 12:00:00',
        ] + $this->normalUser();
        $link = fn (int $userId, string $provider, string $createdAt): array => [
            'user_id' => $userId,
            'provider' => $provider,
            'identifier' => "$provider-$userId",
            'created_at' => $createdAt,
        ];

        $this->prepareDatabase([
            User::class => [
                $user(self::SQUATTED, 'squatted', 0),
                $user(self::CONFIRMED, 'confirmed', 1),
                $user(self::REGISTERED_THROUGH_PROVIDER, 'oauthonly', 0),
                $user(self::NOT_LINKED, 'notlinked', 0),
            ],
            'login_providers' => [
                $link(self::SQUATTED, 'google', '2026-02-01 12:00:00'),
                $link(self::CONFIRMED, 'google', '2026-02-01 12:00:00'),
                // Linked by signing up, a moment after the account was saved.
                $link(self::REGISTERED_THROUGH_PROVIDER, 'discord', '2026-01-01 12:00:03'),
            ],
            AccessToken::class => [
                ['token' => 'squatted-session', 'user_id' => self::SQUATTED, 'last_activity_at' => Carbon::now(), 'type' => 'session_remember'],
                ['token' => 'confirmed-session', 'user_id' => self::CONFIRMED, 'last_activity_at' => Carbon::now(), 'type' => 'session_remember'],
            ],
            ApiKey::class => [
                ['id' => 1, 'key' => 'master', 'user_id' => null, 'created_at' => Carbon::now()],
                ['id' => 2, 'key' => 'squatted', 'user_id' => self::SQUATTED, 'created_at' => Carbon::now()],
                ['id' => 3, 'key' => 'confirmed', 'user_id' => self::CONFIRMED, 'created_at' => Carbon::now()],
            ],
            EmailToken::class => [
                ['token' => 'squatted-email', 'user_id' => self::SQUATTED, 'email' => 'squatter@example.com', 'created_at' => Carbon::now()],
            ],
        ]);
    }

    /**
     * @return array{int, string}
     */
    private function revoke(array $arguments = []): array
    {
        $output = new BufferedOutput();
        $status = $this->console()->run(new ArrayInput(['command' => 'users:revoke-credentials'] + $arguments), $output);

        return [$status, $output->fetch()];
    }

    private function assertUntouched(int $userId): void
    {
        $user = User::findOrFail($userId);

        $this->assertTrue($user->checkPassword('too-obscure'));
        $this->assertTrue($user->loginProviders()->exists());
    }

    private function assertRevoked(int $userId): void
    {
        $user = User::findOrFail($userId);

        $this->assertFalse($user->checkPassword('too-obscure'));
        $this->assertFalse($user->loginProviders()->exists());
        $this->assertFalse($user->accessTokens()->exists());
        $this->assertFalse($user->emailTokens()->exists());
    }

    #[Test]
    public function it_only_lists_unconfirmed_accounts_linked_after_they_were_registered_by_default(): void
    {
        [$status, $output] = $this->revoke();

        $this->assertEquals(Command::SUCCESS, $status);
        $this->assertStringContainsString('squatted@example.com', $output);
        $this->assertStringContainsString('google', $output);
        $this->assertStringNotContainsString('confirmed@example.com', $output);
        $this->assertStringNotContainsString('oauthonly@example.com', $output);
        $this->assertStringNotContainsString('notlinked@example.com', $output);
        $this->assertUntouched(self::SQUATTED);
        $this->assertTrue(AccessToken::where('token', 'squatted-session')->exists());
    }

    #[Test]
    public function it_lists_confirmed_accounts_too_when_asked(): void
    {
        [, $output] = $this->revoke(['--confirmed' => true]);

        $this->assertStringContainsString('squatted@example.com', $output);
        $this->assertStringContainsString('confirmed@example.com', $output);
        $this->assertStringNotContainsString('oauthonly@example.com', $output);
        $this->assertStringContainsString('give their IDs', $output);
    }

    #[Test]
    public function a_link_without_a_date_is_listed(): void
    {
        $this->app();
        LoginProvider::query()->where('user_id', self::REGISTERED_THROUGH_PROVIDER)->update(['created_at' => null]);

        [, $output] = $this->revoke();

        $this->assertStringContainsString('oauthonly@example.com', $output);
    }

    #[Test]
    public function it_revokes_the_credentials_of_the_listed_accounts(): void
    {
        $seen = [];

        $this->extend(
            (new Extend\Event)
                ->listen(CredentialsRevoked::class, function (CredentialsRevoked $event) use (&$seen): void {
                    $seen[] = [CredentialsRevoked::class, $event->user->id];
                })
                ->listen(PasswordChanged::class, function (PasswordChanged $event) use (&$seen): void {
                    $seen[] = [PasswordChanged::class, $event->user->id];
                })
        );

        [$status, $output] = $this->revoke(['--revoke' => true]);

        $this->assertEquals(Command::SUCCESS, $status, $output);
        $this->assertRevoked(self::SQUATTED);
        $this->assertFalse(User::findOrFail(self::SQUATTED)->is_email_confirmed);
        $this->assertUntouched(self::CONFIRMED);
        $this->assertUntouched(self::REGISTERED_THROUGH_PROVIDER);
        $this->assertTrue(AccessToken::where('token', 'confirmed-session')->exists());
        $this->assertEquals(['master', 'confirmed'], ApiKey::query()->orderBy('id')->pluck('key')->all());
        $this->assertEquals([[CredentialsRevoked::class, self::SQUATTED], [PasswordChanged::class, self::SQUATTED]], $seen);
    }

    #[Test]
    public function it_leaves_an_account_alone_that_its_owner_claims_once_it_is_listed(): void
    {
        $claimed = false;
        $this->extend(
            (new Extend\Event)->listen('eloquent.retrieved: '.User::class, function (User $user) use (&$claimed): void {
                if (! $claimed && $user->id === self::SQUATTED) {
                    $claimed = true;
                    User::query()->whereKey(self::SQUATTED)->update(['is_email_confirmed' => true]);
                }
            })
        );

        [$status, $output] = $this->revoke(['--revoke' => true]);

        $this->assertTrue($claimed);
        $this->assertEquals(Command::SUCCESS, $status);
        $this->assertStringContainsString('squatted@example.com', $output);
        $this->assertStringContainsString('Revoked the credentials of 0 account(s).', $output);
        $this->assertUntouched(self::SQUATTED);
    }

    #[Test]
    public function it_revokes_confirmed_accounts_only_by_id(): void
    {
        [$status] = $this->revoke(['--confirmed' => true, '--revoke' => true]);

        $this->assertEquals(Command::INVALID, $status);
        $this->assertUntouched(self::SQUATTED);
        $this->assertUntouched(self::CONFIRMED);

        [$status] = $this->revoke(['user' => [(string) self::CONFIRMED], '--revoke' => true]);

        $this->assertEquals(Command::SUCCESS, $status);
        $this->assertRevoked(self::CONFIRMED);
        $this->assertTrue(User::findOrFail(self::CONFIRMED)->is_email_confirmed);
        $this->assertUntouched(self::SQUATTED);
    }

    #[Test]
    public function it_changes_nothing_when_an_id_is_wrong(): void
    {
        [$unknown] = $this->revoke(['user' => [(string) self::SQUATTED, '999'], '--revoke' => true]);
        [$notAnId] = $this->revoke(['user' => ['squatted'], '--revoke' => true]);

        $this->assertEquals(Command::INVALID, $unknown);
        $this->assertEquals(Command::INVALID, $notAnId);
        $this->assertUntouched(self::SQUATTED);
    }

    #[Test]
    public function a_failing_listener_does_not_stop_the_other_accounts(): void
    {
        $this->extend(
            (new Extend\Event)->listen(CredentialsRevoked::class, function (CredentialsRevoked $event): void {
                if ($event->user->id === self::SQUATTED) {
                    throw new RuntimeException('Listener failed.');
                }
            })
        );

        [$status, $output] = $this->revoke(['user' => [(string) self::SQUATTED, (string) self::CONFIRMED], '--revoke' => true]);

        $this->assertEquals(Command::FAILURE, $status);
        $this->assertStringContainsString('Listener failed.', $output);
        $this->assertStringContainsString('Revoked the credentials of 2 account(s).', $output);
        $this->assertRevoked(self::SQUATTED);
        $this->assertRevoked(self::CONFIRMED);
    }
}
