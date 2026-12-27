<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\users;

use Carbon\Carbon;
use Flarum\Api\ApiKey;
use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Command\ConfirmEmail;
use Flarum\User\EmailToken;
use Flarum\User\Event\PasswordChanged;
use Flarum\User\User;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Mail\Events\MessageSending;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class EmailRequestThrottleTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extend(
            (new Extend\Csrf)->exemptRoute('globalLogout')->exemptRoute('users.create')
        );

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                [
                    'id' => 3,
                    'username' => 'normal2',
                    'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', // BCrypt hash for "too-obscure"
                    'email' => 'normal2@machine.local',
                    'is_email_confirmed' => 0,
                ],
            ],
            ApiKey::class => [
                ['key' => 'mastertoken', 'user_id' => null, 'created_at' => Carbon::now()->toDateTimeString()],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    #[Test]
    public function logging_out_everywhere_cancels_an_email_change_but_does_not_reset_the_limit()
    {
        $this->assertEquals(200, $this->changeEmail(2, 'one@machine.local'));

        $this->logOutEverywhere(2);

        $this->assertEquals(0, EmailToken::query()->where('user_id', 2)->count());
        $this->assertEquals(429, $this->changeEmail(2, 'two@machine.local'));
        $this->assertEquals(0, EmailToken::query()->where('user_id', 2)->count());
    }

    #[Test]
    public function logging_out_everywhere_does_not_reset_the_activation_email_limit()
    {
        $this->assertEquals(204, $this->sendActivation(3));

        $this->logOutEverywhere(3);

        $this->assertEquals(429, $this->sendActivation(3));
    }

    #[Test]
    public function changing_the_password_does_not_reset_the_limit()
    {
        $this->assertEquals(200, $this->changeEmail(2, 'one@machine.local'));

        $user = User::query()->find(2);
        $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new PasswordChanged($user));

        $this->assertEquals(0, EmailToken::query()->where('user_id', 2)->count());
        $this->assertEquals(429, $this->changeEmail(2, 'two@machine.local'));
    }

    #[Test]
    public function confirming_an_email_change_does_not_reset_the_limit()
    {
        $this->assertEquals(200, $this->changeEmail(2, 'one@machine.local'));

        $token = EmailToken::query()->where('user_id', 2)->value('token');
        $this->app()->getContainer()->make(BusDispatcher::class)->dispatch(new ConfirmEmail($token));

        $this->assertEquals('one@machine.local', User::query()->find(2)->email);
        $this->assertEquals(429, $this->changeEmail(2, 'two@machine.local'));
    }

    #[Test]
    public function the_wait_starts_at_the_last_email()
    {
        Carbon::setTestNow($start = Carbon::now());
        $this->assertEquals(200, $this->changeEmail(3, 'one@machine.local'));

        Carbon::setTestNow($start->copy()->addSeconds(240));
        $this->assertEquals(204, $this->sendActivation(3));

        Carbon::setTestNow($start->copy()->addSeconds(330));
        $this->assertEquals(429, $this->changeEmail(3, 'two@machine.local'));

        Carbon::setTestNow($start->copy()->addSeconds(570));
        $this->assertEquals(200, $this->changeEmail(3, 'two@machine.local'));
    }

    #[Test]
    public function the_activation_email_limit_ignores_the_case_of_the_address()
    {
        $this->assertEquals(200, $this->changeEmail(3, 'NORMAL2@machine.local'));
        $this->assertEquals(429, $this->sendActivation(3));
    }

    #[Test]
    public function an_email_change_whose_email_failed_is_counted()
    {
        $this->failMails();

        $this->assertEquals(500, $this->changeEmail(2, 'one@machine.local'));
        $this->logOutEverywhere(2);
        $this->assertEquals(429, $this->changeEmail(2, 'two@machine.local'));
    }

    #[Test]
    public function an_activation_email_that_failed_is_counted()
    {
        $this->failMails();

        $this->assertEquals(500, $this->sendActivation(3));
        $this->logOutEverywhere(3);
        $this->assertEquals(429, $this->sendActivation(3));
    }

    #[Test]
    public function refused_requests_are_not_counted()
    {
        $this->assertEquals(401, $this->changeEmail(2, 'one@machine.local', password: 'wrong'));
        $this->assertEquals(422, $this->changeEmail(2, 'not-an-email'));
        $this->assertEquals(200, $this->changeEmail(2, 'one@machine.local'));
    }

    #[Test]
    public function one_member_does_not_limit_another()
    {
        $this->assertEquals(200, $this->changeEmail(2, 'one@machine.local'));
        $this->assertEquals(200, $this->changeEmail(3, 'two@machine.local'));
    }

    #[Test]
    public function an_email_change_does_not_hold_back_the_activation_email()
    {
        $this->assertEquals(200, $this->changeEmail(3, 'one@machine.local'));
        $this->assertEquals(204, $this->sendActivation(3));
        $this->assertEquals(429, $this->sendActivation(3));
    }

    #[Test]
    public function an_activation_email_holds_back_an_email_change()
    {
        $this->assertEquals(204, $this->sendActivation(3));
        $this->assertEquals(429, $this->changeEmail(3, 'one@machine.local'));
    }

    #[Test]
    public function the_email_sent_at_sign_up_is_counted()
    {
        $response = $this->send($this->request('POST', '/api/users', [
            'json' => ['data' => ['attributes' => [
                'username' => 'newcomer',
                'password' => 'too-obscure',
                'email' => 'newcomer@machine.local',
            ]]],
        ]));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $userId = User::query()->where('username', 'newcomer')->value('id');

        $this->assertEquals(429, $this->sendActivation($userId));
        $this->assertEquals(429, $this->changeEmail($userId, 'one@machine.local'));
    }

    #[Test]
    public function requests_made_with_an_api_key_are_not_limited()
    {
        foreach (['one', 'two'] as $name) {
            $response = $this->send(
                $this->request('PATCH', '/api/users/2', ['json' => $this->emailChangeBody("$name@machine.local")])
                    ->withAddedHeader('Authorization', 'Token mastertoken; userId=2')
            );

            $this->assertEquals(200, $response->getStatusCode(), $name);
        }
    }

    protected function changeEmail(int $userId, string $email, string $password = 'too-obscure'): int
    {
        return $this->send($this->request('PATCH', "/api/users/$userId", [
            'authenticatedAs' => $userId,
            'json' => $this->emailChangeBody($email, $password),
        ]))->getStatusCode();
    }

    protected function emailChangeBody(string $email, string $password = 'too-obscure'): array
    {
        return [
            'data' => ['attributes' => ['email' => $email]],
            'meta' => ['password' => $password],
        ];
    }

    protected function sendActivation(int $userId): int
    {
        return $this->send(
            $this->request('POST', "/api/users/$userId/send-confirmation", ['authenticatedAs' => $userId])
        )->getStatusCode();
    }

    protected function logOutEverywhere(int $userId): void
    {
        $response = $this->send($this->request('POST', '/global-logout', ['authenticatedAs' => $userId]));

        $this->assertEquals(204, $response->getStatusCode());
    }

    protected function failMails(): void
    {
        $this->app()->getContainer()->make(Dispatcher::class)->listen(MessageSending::class, function () {
            throw new RuntimeException('The mail server is down.');
        });
    }
}
