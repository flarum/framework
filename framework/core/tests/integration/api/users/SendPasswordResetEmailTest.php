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
use Flarum\Api\ForgotPasswordValidator;
use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\PasswordToken;
use Flarum\User\Throttler\PasswordResetThrottler;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Mail\Events\MessageSending;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

class SendPasswordResetEmailTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected int $mailsSent = 0;

    protected bool $failNextMail = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extend(
            (new Extend\Csrf)->exemptRoute('forgot')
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
                    'last_seen_at' => Carbon::now()->subSecond(),
                ],
            ],
            ApiKey::class => [
                ['key' => 'mastertoken', 'user_id' => null, 'created_at' => Carbon::now()->toDateTimeString()],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        PasswordResetThrottler::$timeout = 300;
        PasswordResetThrottler::$maxRequestsPerIp = 30;
        PasswordResetThrottler::$ipDecaySeconds = 900;

        parent::tearDown();
    }

    #[Test]
    public function users_can_send_password_reset_emails_in_moderate_intervals()
    {
        PasswordResetThrottler::$timeout = 1;

        $this->assertEquals(204, $this->requestReset('normal2@machine.local', authenticatedAs: 3)->getStatusCode());
        $token = $this->tokenOf(3);

        sleep(2);

        $this->assertEquals(204, $this->requestReset('normal2@machine.local', authenticatedAs: 3)->getStatusCode());
        $this->assertNotEquals($token, $this->tokenOf(3));
    }

    #[Test]
    public function users_cant_send_password_reset_emails_too_fast()
    {
        $this->assertEquals(204, $this->requestReset('normal2@machine.local', authenticatedAs: 3)->getStatusCode());
        $this->assertEquals(429, $this->requestReset('normal2@machine.local', authenticatedAs: 3)->getStatusCode());
    }

    #[Test]
    public function guests_cant_send_password_reset_emails_too_fast()
    {
        $this->assertEquals(204, $this->requestReset('normal@machine.local')->getStatusCode());
        $token = $this->tokenOf(2);

        $this->assertEquals(429, $this->requestReset('normal@machine.local')->getStatusCode());
        $this->assertEquals($token, $this->tokenOf(2));
    }

    #[Test]
    public function users_cant_send_password_reset_emails_for_someone_else_too_fast()
    {
        $this->assertEquals(204, $this->requestReset('normal@machine.local', authenticatedAs: 3)->getStatusCode());
        $this->assertEquals(429, $this->requestReset('normal@machine.local', authenticatedAs: 3)->getStatusCode());
    }

    #[Test]
    public function the_address_is_counted_whatever_its_case_and_surrounding_spaces()
    {
        $this->assertEquals(204, $this->requestReset('normal@machine.local')->getStatusCode());
        $this->assertEquals(429, $this->requestReset('NORMAL@Machine.local')->getStatusCode());
        $this->assertEquals(429, $this->requestReset(' normal@machine.local ')->getStatusCode());
    }

    #[Test]
    public function others_can_still_ask_for_a_reset_but_the_account_gets_no_second_email()
    {
        $this->captureMails();

        $this->assertEquals(204, $this->requestReset('normal@machine.local', ip: '10.0.0.1')->getStatusCode());
        $token = $this->tokenOf(2);
        $this->assertNotNull($token);

        // A refusal here would tell the second requester that someone else had asked.
        $this->assertEquals(204, $this->requestReset('normal@machine.local', ip: '10.0.0.2')->getStatusCode());
        $this->assertEquals($token, $this->tokenOf(2));
        $this->assertEquals(1, $this->mailsSent);
    }

    #[Test]
    public function a_reset_whose_email_failed_can_be_asked_for_again()
    {
        $this->captureMails();
        $this->failNextMail = true;

        $this->assertEquals(500, $this->requestReset('normal@machine.local')->getStatusCode());
        $this->assertNull($this->tokenOf(2));

        $this->assertEquals(204, $this->requestReset('normal@machine.local')->getStatusCode());
        $this->assertNotNull($this->tokenOf(2));
        $this->assertEquals(2, $this->mailsSent);
    }

    #[Test]
    public function requests_made_with_an_api_key_are_neither_limited_nor_counted()
    {
        foreach (range(1, 3) as $i) {
            $response = $this->send(
                $this->resetRequest('missing@machine.local')->withAddedHeader('Authorization', 'Token mastertoken; userId=1')
            );

            $this->assertEquals(204, $response->getStatusCode(), "Request $i");
        }

        $this->assertEquals(204, $this->requestReset('missing@machine.local')->getStatusCode());
    }

    #[Test]
    public function other_addresses_are_not_limited_by_one()
    {
        $this->assertEquals(204, $this->requestReset('normal@machine.local')->getStatusCode());
        $this->assertEquals(204, $this->requestReset('normal2@machine.local')->getStatusCode());
    }

    #[Test]
    public function one_ip_address_asking_for_many_addresses_is_limited()
    {
        PasswordResetThrottler::$maxRequestsPerIp = 3;

        foreach (range(1, 3) as $i) {
            $this->assertEquals(204, $this->requestReset("missing$i@machine.local")->getStatusCode(), "Request $i");
        }

        $this->assertEquals(429, $this->requestReset('normal@machine.local')->getStatusCode());
        $this->assertEquals(204, $this->requestReset('normal@machine.local', ip: '10.0.0.2')->getStatusCode());
    }

    #[Test]
    public function the_ip_address_limit_expires()
    {
        // The cache counts whole seconds, so leave room either side.
        PasswordResetThrottler::$maxRequestsPerIp = 1;
        PasswordResetThrottler::$ipDecaySeconds = 3;

        $this->assertEquals(204, $this->requestReset('missing1@machine.local')->getStatusCode());
        $this->assertEquals(429, $this->requestReset('missing2@machine.local')->getStatusCode());

        sleep(4);

        $this->assertEquals(204, $this->requestReset('missing3@machine.local')->getStatusCode());
    }

    #[Test]
    public function requests_that_fail_validation_are_not_counted()
    {
        PasswordResetThrottler::$maxRequestsPerIp = 2;

        $this->assertEquals(422, $this->requestReset('')->getStatusCode());
        $this->assertEquals(422, $this->requestReset('')->getStatusCode());
        $this->assertEquals(422, $this->requestReset('not-an-email')->getStatusCode());
        $this->assertEquals(204, $this->requestReset('normal@machine.local')->getStatusCode());
    }

    #[Test]
    public function requests_refused_by_an_extensions_validation_are_not_counted()
    {
        $this->extend((new Extend\Validator(ForgotPasswordValidator::class))->configure(function ($flarumValidator, $validator) {
            $validator->setRules(['captcha' => ['required']] + $validator->getRules());
        }));

        $this->assertEquals(422, $this->requestReset('normal@machine.local')->getStatusCode());
        $this->assertEquals(204, $this->requestReset('normal@machine.local', extra: ['captcha' => 'solved'])->getStatusCode());
    }

    #[Test]
    public function request_password_reset_does_not_leak_user_existence()
    {
        $this->assertEquals(204, $this->requestReset('missing_user@machine.local', authenticatedAs: 3)->getStatusCode());
    }

    #[Test]
    public function unknown_addresses_are_limited_like_known_ones()
    {
        $this->assertEquals(204, $this->requestReset('missing_user@machine.local')->getStatusCode());
        $this->assertEquals(429, $this->requestReset('missing_user@machine.local')->getStatusCode());
    }

    protected function requestReset(string $email, ?int $authenticatedAs = null, string $ip = '127.0.0.1', array $extra = []): ResponseInterface
    {
        $request = $this->resetRequest($email, $ip, $extra);

        if ($authenticatedAs) {
            $request = $this->requestAsUser($request, $authenticatedAs);
        }

        return $this->send($request);
    }

    protected function resetRequest(string $email, string $ip = '127.0.0.1', array $extra = []): ServerRequestInterface
    {
        return $this->requestWithJsonBody(
            new ServerRequest(['REMOTE_ADDR' => $ip], [], '/api/forgot', 'POST'),
            ['email' => $email] + $extra
        );
    }

    protected function captureMails(): void
    {
        $this->app()->getContainer()->make(Dispatcher::class)->listen(MessageSending::class, function () {
            $this->mailsSent++;

            if ($this->failNextMail) {
                $this->failNextMail = false;

                throw new RuntimeException('The mail server is down.');
            }
        });
    }

    protected function tokenOf(int $userId): ?string
    {
        return PasswordToken::query()->where('user_id', $userId)->value('token');
    }
}
