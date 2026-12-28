<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Audit\Tests\integration;

use Flarum\Audit\AuditLog;
use Flarum\Audit\Testing\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository;
use PHPUnit\Framework\Attributes\Test;

class LoginFailedTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                [
                    'id' => 3,
                    'username' => 'user3',
                    'email' => 'user3@example.com',
                    'is_email_confirmed' => true,
                    'password' => '$2y$04$3gJO9MUZIyJbOxMbrW2JW.qa8EDxGXSqjYYI7KWZyyg0j6169Udfu', // "secret"
                ],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        // The login throttler's counts live in the cache, which outlives each test.
        $this->app()->getContainer()->make(Repository::class)->clear();

        parent::tearDown();
    }

    #[Test]
    public function a_wrong_password_is_logged_against_the_account()
    {
        $this->logIn('user3', 'incorrect');

        $this->assertLogExists('user.login_failed', [
            'matched' => true,
            'user_id' => 3,
        ], null);
    }

    #[Test]
    public function a_wrong_password_on_the_login_form_is_logged_once()
    {
        $this->sendForumCsrfRequest('POST', '/login', [
            'json' => [
                'identification' => 'user3@example.com',
                'password' => 'incorrect',
            ],
        ], 401);

        $this->assertLogExists('user.login_failed', [
            'matched' => true,
            'user_id' => 3,
        ], null);
        $this->assertEquals(1, AuditLog::query()->where('action', 'user.login_failed')->count());
    }

    #[Test]
    public function an_unknown_identification_is_logged_without_keeping_it()
    {
        $this->logIn('a-password-typed-in-the-wrong-box', 'incorrect');

        $this->assertLogExists('user.login_failed', [
            'matched' => false,
        ], null);
    }

    #[Test]
    public function a_successful_login_is_not_logged_as_failed()
    {
        $this->logIn('user3', 'secret', 200);

        $this->assertLogDoesntExist('user.login_failed');
    }

    #[Test]
    public function logins_refused_by_the_throttler_are_not_logged()
    {
        foreach (range(1, 5) as $attempt) {
            $this->logIn('user3', 'incorrect');
        }

        $this->logIn('user3', 'incorrect', 429);

        $this->assertEquals(5, AuditLog::query()->where('action', 'user.login_failed')->count());
    }

    protected function logIn(string $identification, string $password, int $status = 401): void
    {
        $this->sendForumCsrfRequest('POST', '/api/token', [
            'json' => ['identification' => $identification, 'password' => $password],
        ], $status);
    }
}
