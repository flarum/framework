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
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\PasswordConfirmation;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class PasswordConfirmationFailedTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);
    }

    #[Test]
    public function a_wrong_password_is_logged_against_the_signed_in_member()
    {
        $this->changeEmail('incorrect', 401);

        $this->assertLogExists('user.password_confirmation_failed', ['user_id' => 2], 2);
    }

    #[Test]
    public function the_right_password_is_not_logged_as_failed()
    {
        $this->changeEmail('too-obscure', 200);

        $this->assertLogDoesntExist('user.password_confirmation_failed');
    }

    #[Test]
    public function attempts_refused_by_the_limit_are_not_logged()
    {
        foreach (range(1, 5) as $attempt) {
            $this->changeEmail('incorrect', 401);
        }

        $this->changeEmail('incorrect', 429);

        $this->assertEquals(5, AuditLog::query()->where('action', 'user.password_confirmation_failed')->count());
    }

    #[Test]
    public function a_wrong_password_outside_a_request_is_logged_without_an_actor()
    {
        $confirmation = $this->app()->getContainer()->make(PasswordConfirmation::class);

        $this->assertFalse($confirmation->check(User::findOrFail(2), 'incorrect'));

        $this->assertLogExists('user.password_confirmation_failed', ['user_id' => 2], null, ip: null);
    }

    protected function changeEmail(string $password, int $status): void
    {
        $this->sendSuccessfulRequest('PATCH', '/api/users/2', [
            'json' => [
                'data' => ['attributes' => ['email' => 'new@example.com']],
                'meta' => ['password' => $password],
            ],
        ], $status, 2);
    }
}
