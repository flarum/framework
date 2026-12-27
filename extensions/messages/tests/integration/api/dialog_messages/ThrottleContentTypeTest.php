<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialog_messages;

use Carbon\Carbon;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\DialogMessageThrottler;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

/**
 * The limits that depend on what is in the body hold when the request doesn't
 * say its body is JSON.
 */
class ThrottleContentTypeTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages');
        $this->setting('flarum-messages.allow_group_names', '1');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1],
            ],
            Dialog::class => [
                ['id' => 90, 'type' => 'group', 'first_message_id' => 90, 'last_message_id' => 90, 'created_at' => Carbon::now()->subHours(2)],
            ],
            'dialog_user' => [
                ['dialog_id' => 90, 'user_id' => 3, 'joined_at' => Carbon::now()->subHours(2)],
                ['dialog_id' => 90, 'user_id' => 4, 'joined_at' => Carbon::now()->subHours(2)],
            ],
        ]);
    }

    private function sendAsText(string $method, string $path, array $data): ResponseInterface
    {
        return $this->send(
            $this->request($method, $path, ['authenticatedAs' => 3])
                ->withHeader('Content-Type', 'text/plain')
                ->withBody((new StreamFactory())->createStream(json_encode(['data' => $data])))
        );
    }

    private function assertThrottled(ResponseInterface $response): void
    {
        $this->assertEquals(429, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function opening_too_many_conversations(): void
    {
        $dialogs = $messages = [];

        for ($i = 0; $i < DialogMessageThrottler::$newDialogsPerHour; $i++) {
            $dialogs[] = ['id' => 200 + $i, 'type' => 'direct', 'created_at' => Carbon::now()->subMinutes(30)];
            $messages[] = ['id' => 200 + $i, 'dialog_id' => 200 + $i, 'user_id' => 3, 'content' => 'Hello', 'number' => 1, 'created_at' => Carbon::now()->subMinutes(30)];
        }

        $this->prepareDatabase([Dialog::class => $dialogs, DialogMessage::class => $messages]);

        $this->assertThrottled($this->sendAsText('POST', '/api/dialog-messages', [
            'type' => 'dialog-messages', 'attributes' => ['content' => 'One more', 'users' => [['id' => 5]]],
        ]));
    }

    #[Test]
    public function reaching_too_many_people(): void
    {
        $this->prepareDatabase([
            Dialog::class => [
                ['id' => 200, 'type' => 'group', 'recipient_count' => DialogMessageThrottler::$newRecipientsPerHour, 'created_at' => Carbon::now()->subMinutes(30)],
            ],
            DialogMessage::class => [
                ['id' => 200, 'dialog_id' => 200, 'user_id' => 3, 'content' => 'Hello', 'number' => 1, 'created_at' => Carbon::now()->subMinutes(30)],
            ],
        ]);

        $this->assertThrottled($this->sendAsText('POST', '/api/dialog-messages', [
            'type' => 'dialog-messages', 'attributes' => ['content' => 'One more', 'users' => [['id' => 5]]],
        ]));
    }

    #[Test]
    public function bringing_too_many_people_into_a_group(): void
    {
        $this->prepareDatabase([
            DialogMessage::class => [
                ['id' => 90, 'dialog_id' => 90, 'user_id' => 3, 'content' => 'Hi', 'number' => 1, 'created_at' => Carbon::now()->subHours(2)],
                ['id' => 91, 'dialog_id' => 90, 'user_id' => 3, 'type' => 'usersAdded', 'content' => json_encode(['users' => range(100, 99 + DialogMessageThrottler::$newRecipientsPerHour)]), 'number' => 2, 'created_at' => Carbon::now()->subMinutes(10)],
            ],
        ]);

        $this->assertThrottled($this->sendAsText('POST', '/api/dialogs/90/add-members', [
            'type' => 'dialogs', 'id' => '90', 'attributes' => ['users' => [['id' => 5]]],
        ]));
    }

    #[Test]
    public function renaming_a_group_straight_after_a_message(): void
    {
        $this->prepareDatabase([
            DialogMessage::class => [
                ['id' => 90, 'dialog_id' => 90, 'user_id' => 3, 'content' => 'Hi', 'number' => 1, 'created_at' => Carbon::now()],
            ],
        ]);

        $this->assertThrottled($this->sendAsText('PATCH', '/api/dialogs/90', [
            'type' => 'dialogs', 'id' => '90', 'attributes' => ['name' => 'Renamed'],
        ]));
    }
}
