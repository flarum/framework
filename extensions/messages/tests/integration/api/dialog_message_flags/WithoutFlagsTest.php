<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialog_message_flags;

use Carbon\Carbon;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class WithoutFlagsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
            ],
            Dialog::class => [
                ['id' => 201, 'type' => 'direct', 'first_message_id' => 301, 'last_message_id' => 301, 'last_message_at' => Carbon::now(), 'created_at' => Carbon::now()->subHour()],
            ],
            DialogMessage::class => [
                ['id' => 301, 'dialog_id' => 201, 'user_id' => 4, 'content' => '<t><p>Hi</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subMinutes(30)],
            ],
            'dialog_user' => [
                ['dialog_id' => 201, 'user_id' => 3, 'joined_at' => Carbon::now()->subHour()],
                ['dialog_id' => 201, 'user_id' => 4, 'joined_at' => Carbon::now()->subHour()],
            ],
        ]);
    }

    #[Test]
    public function there_is_nowhere_to_send_a_report(): void
    {
        $response = $this->send($this->request('POST', '/api/dialog-message-flags', [
            'authenticatedAs' => 3,
            'json' => ['data' => [
                'type' => 'dialog-message-flags',
                'attributes' => ['reason' => 'spam'],
                'relationships' => ['message' => ['data' => ['type' => 'dialog-messages', 'id' => '301']]],
            ]],
        ]));

        $this->assertEquals(404, $response->getStatusCode());
    }

    #[Test]
    public function messages_and_the_forum_say_nothing_about_reports(): void
    {
        $message = json_decode((string) $this->send($this->request('GET', '/api/dialog-messages/301', ['authenticatedAs' => 3]))->getBody(), true);
        $forum = json_decode((string) $this->send($this->request('GET', '/api', ['authenticatedAs' => 1]))->getBody(), true);

        $this->assertArrayNotHasKey('canFlag', $message['data']['attributes']);
        $this->assertArrayNotHasKey('canViewMessageFlags', $forum['data']['attributes']);
    }
}
