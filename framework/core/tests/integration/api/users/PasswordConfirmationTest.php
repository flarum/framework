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
use Flarum\Post\Exception\FloodingException;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Event\PasswordConfirmationFailed;
use Flarum\User\PasswordConfirmation;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

class PasswordConfirmationTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'other', 'email' => 'other@machine.local', 'is_email_confirmed' => 1, 'password' => $this->normalUser()['password']],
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
    public function wrong_passwords_are_limited()
    {
        $events = $this->recordFailures();

        $this->failConfirmations(5);
        $this->assertCount(5, $events);

        $response = $this->changeEmail('incorrect');

        $this->assertEquals(429, $response->getStatusCode());
        $this->assertEquals('too_many_requests', json_decode((string) $response->getBody(), true)['errors'][0]['code']);
        $this->assertCount(5, $events, 'A refused attempt dispatches nothing');
    }

    #[Test]
    public function the_right_password_is_refused_while_limited()
    {
        $this->failConfirmations(5);

        $this->assertEquals(429, $this->changeEmail('too-obscure')->getStatusCode());
    }

    #[Test]
    public function the_right_password_clears_the_count()
    {
        // An invalid address, so that no email is sent and its own limit doesn't start.
        foreach (range(1, 2) as $round) {
            $this->failConfirmations(4);
            $this->assertEquals(422, $this->changeEmail('too-obscure', email: 'invalid')->getStatusCode(), "Round $round");
        }
    }

    #[Test]
    public function the_limit_holds_whatever_the_address()
    {
        $this->failConfirmations(5);

        $this->assertEquals(429, $this->changeEmail('too-obscure', ip: '192.0.2.2')->getStatusCode());
    }

    #[Test]
    public function other_members_are_not_limited()
    {
        $this->failConfirmations(5);

        $this->assertEquals(200, $this->changeEmail('too-obscure', userId: 3)->getStatusCode());
    }

    #[Test]
    public function the_member_can_still_log_in_and_edit_the_rest_of_their_profile()
    {
        $this->failConfirmations(5);

        $this->assertEquals(200, $this->logIn('too-obscure')->getStatusCode());

        $this->assertEquals(200, $this->send($this->request('PATCH', '/api/users/2', [
            'authenticatedAs' => 2,
            'json' => ['data' => ['attributes' => ['preferences' => ['discloseOnline' => false]]]],
        ]))->getStatusCode());
    }

    #[Test]
    public function failed_logins_do_not_limit_confirmations()
    {
        foreach (range(1, 5) as $attempt) {
            $this->assertEquals(401, $this->logIn('incorrect')->getStatusCode(), "Attempt $attempt");
        }

        $this->assertEquals(429, $this->logIn('too-obscure')->getStatusCode());

        $this->assertEquals(200, $this->changeEmail('too-obscure')->getStatusCode());
    }

    #[Test]
    public function the_limit_expires()
    {
        Carbon::setTestNow($start = Carbon::now());
        $this->failConfirmations(5);

        Carbon::setTestNow($start->copy()->addSeconds(299));
        $this->assertEquals(429, $this->changeEmail('too-obscure')->getStatusCode());

        Carbon::setTestNow($start->copy()->addSeconds(301));

        $this->assertEquals(200, $this->changeEmail('too-obscure')->getStatusCode());
    }

    #[Test]
    #[DataProvider('unusablePasswords')]
    public function a_password_that_is_not_text_is_wrong(mixed $password)
    {
        $this->assertEquals(401, $this->changeEmail($password)->getStatusCode());
    }

    public static function unusablePasswords(): array
    {
        return [
            'missing' => [null],
            'array' => [['too-obscure']],
            'boolean' => [true],
        ];
    }

    #[Test]
    public function a_password_sent_as_a_number_can_be_right()
    {
        $this->app();
        User::findOrFail(2)->changePassword('12345678')->save();

        $this->assertEquals(200, $this->changeEmail(12345678)->getStatusCode());
    }

    #[Test]
    public function requests_made_with_an_api_key_are_limited_too()
    {
        $request = fn (string $password) => $this->changeEmailRequest($password)
            ->withHeader('Authorization', 'Token mastertoken; userId=2');

        foreach (range(1, 5) as $attempt) {
            $this->assertEquals(401, $this->send($request('incorrect'))->getStatusCode(), "Attempt $attempt");
        }

        $this->assertEquals(429, $this->send($request('too-obscure'))->getStatusCode());
    }

    #[Test]
    public function it_limits_code_that_runs_outside_a_request()
    {
        $confirmation = $this->app()->getContainer()->make(PasswordConfirmation::class);
        $user = User::findOrFail(2);

        foreach (range(1, 5) as $attempt) {
            $this->assertFalse($confirmation->check($user, 'incorrect'), "Attempt $attempt");
        }

        $this->expectException(FloodingException::class);

        $confirmation->check($user, 'too-obscure');
    }

    #[Test]
    public function an_attempt_made_while_another_is_counted_is_refused()
    {
        $events = $this->recordFailures();
        $container = $this->app()->getContainer();
        $lock = $container->make(Repository::class)->getStore()->lock('password-confirmation:2:lock', 10);
        $this->assertTrue($lock->get());

        $this->assertEquals(429, $this->changeEmail('too-obscure')->getStatusCode());
        $this->assertEquals(429, $this->changeEmail('incorrect')->getStatusCode());
        $this->assertCount(0, $events);

        $lock->release();

        $this->assertEquals(200, $this->changeEmail('too-obscure')->getStatusCode());
    }

    #[Test]
    public function each_wrong_password_dispatches_an_event()
    {
        $events = $this->recordFailures();

        $this->failConfirmations(2);

        $this->assertCount(2, $events);
        $this->assertEquals(2, $events[0]->user->id);
    }

    #[Test]
    public function the_right_password_does_not_dispatch_an_event()
    {
        $events = $this->recordFailures();

        $this->assertEquals(200, $this->changeEmail('too-obscure')->getStatusCode());

        $this->assertCount(0, $events);
    }

    /**
     * @return \ArrayObject<int, PasswordConfirmationFailed>
     */
    private function recordFailures(): \ArrayObject
    {
        $events = new \ArrayObject();

        $this->app()->getContainer()->make(Dispatcher::class)->listen(PasswordConfirmationFailed::class, function (PasswordConfirmationFailed $event) use ($events): void {
            $events[] = $event;
        });

        return $events;
    }

    private function failConfirmations(int $times): void
    {
        foreach (range(1, $times) as $attempt) {
            $this->assertEquals(401, $this->changeEmail('incorrect')->getStatusCode(), "Attempt $attempt");
        }
    }

    private function logIn(string $password): ResponseInterface
    {
        return $this->send($this->requestWithJsonBody(
            new ServerRequest(['REMOTE_ADDR' => '192.0.2.1'], [], '/api/token', 'POST'),
            ['identification' => 'normal', 'password' => $password]
        ));
    }

    private function changeEmail(mixed $password, int $userId = 2, string $email = 'new@machine.local', string $ip = '192.0.2.1'): ResponseInterface
    {
        return $this->send($this->requestAsUser($this->changeEmailRequest($password, $userId, $email, $ip), $userId));
    }

    private function changeEmailRequest(mixed $password, int $userId = 2, string $email = 'new@machine.local', string $ip = '192.0.2.1'): ServerRequestInterface
    {
        return $this->requestWithJsonBody(new ServerRequest(['REMOTE_ADDR' => $ip], [], "/api/users/$userId", 'PATCH'), [
            'data' => ['attributes' => ['email' => $email]],
            'meta' => ['password' => $password],
        ]);
    }
}
