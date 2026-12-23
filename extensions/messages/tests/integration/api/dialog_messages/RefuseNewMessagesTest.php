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
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * A member can refuse new conversations. Nobody can start one with them, or
 * put them in a new group, except those who may message users who can't
 * reply. Conversations they are already in carry on.
 */
class RefuseNewMessagesTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1, 'preferences' => json_encode(['refuseNewMessages' => true])],
                ['id' => 5, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1],
                ['id' => 6, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 7, 'username' => 'dave', 'email' => 'dave@machine.local', 'is_email_confirmed' => 1, 'preferences' => json_encode(['refuseNewMessages' => true])],
            ],
            'group_user' => [
                ['user_id' => 6, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'dialog.messageUsersWithoutPermission', 'group_id' => 4],
            ],
            // Carol and bob were talking before he turned new messages away.
            Dialog::class => [
                ['id' => 201, 'type' => 'direct', 'first_message_id' => 201, 'last_message_id' => 201, 'last_message_at' => Carbon::now()->subHour(), 'created_at' => Carbon::now()->subHour()],
            ],
            DialogMessage::class => [
                ['id' => 201, 'dialog_id' => 201, 'user_id' => 5, 'content' => '<t><p>Hi bob</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subHour()],
            ],
            'dialog_user' => [
                ['dialog_id' => 201, 'user_id' => 4, 'joined_at' => Carbon::now()->subHour()],
                ['dialog_id' => 201, 'user_id' => 5, 'joined_at' => Carbon::now()->subHour(), 'last_read_message_id' => 201],
            ],
        ]);
    }

    protected function sendMessage(int $from, array $to = [], ?int $dialogId = null): array
    {
        $data = ['type' => 'dialog-messages', 'attributes' => ['content' => 'Hello']];

        if ($dialogId) {
            $data['relationships'] = ['dialog' => ['data' => ['type' => 'dialogs', 'id' => (string) $dialogId]]];
        } else {
            $data['attributes']['users'] = array_map(fn (int $id): array => ['id' => $id], $to);
        }

        $response = $this->send($this->request('POST', '/api/dialog-messages', ['authenticatedAs' => $from, 'json' => ['data' => $data]]));

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    protected function userAttributes(int $as, int $id): array
    {
        $response = $this->send($this->request('GET', "/api/users/$id", ['authenticatedAs' => $as]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['data']['attributes'];
    }

    #[Test]
    public function nobody_can_start_a_conversation_with_a_member_who_refuses_them(): void
    {
        [$status, $body] = $this->sendMessage(3, [4]);

        $this->assertEquals(422, $status, json_encode($body));
        $this->assertEquals('/data/attributes/users', $body['errors'][0]['source']['pointer'] ?? null, json_encode($body));
        $this->assertStringContainsString('bob', $body['errors'][0]['detail']);
        $this->assertFalse(Dialog::query()->whereRelation('users', 'user_id', 3)->exists());
    }

    #[Test]
    public function nor_put_them_in_a_new_group(): void
    {
        [$status, $body] = $this->sendMessage(3, [4, 5]);

        $this->assertEquals(422, $status, json_encode($body));
        $this->assertFalse(Dialog::query()->whereRelation('users', 'user_id', 3)->exists());
    }

    #[Test]
    public function a_conversation_they_are_already_in_carries_on(): void
    {
        [$status, $body] = $this->sendMessage(5, dialogId: 201);
        $this->assertEquals(201, $status, json_encode($body));
    }

    #[Test]
    public function writing_to_them_directly_continues_that_conversation(): void
    {
        [$status, $body] = $this->sendMessage(5, [4]);
        $this->assertEquals(201, $status, json_encode($body));
        $this->assertEquals('201', $body['data']['relationships']['dialog']['data']['id']);
    }

    #[Test]
    public function but_not_as_a_new_group_with_the_same_person(): void
    {
        [$status, $body] = $this->sendMessage(5, [4, 3]);

        $this->assertEquals(422, $status, json_encode($body));
    }

    #[Test]
    public function those_who_may_message_users_who_cannot_reply_still_can(): void
    {
        [$status, $body] = $this->sendMessage(6, [4]);

        $this->assertEquals(201, $status, json_encode($body));
    }

    #[Test]
    public function they_can_still_start_conversations_themselves(): void
    {
        [$status, $body] = $this->sendMessage(4, [3]);

        $this->assertEquals(201, $status, json_encode($body));
    }

    #[Test]
    public function the_recipient_picker_is_told_who_refuses_and_who_can_still_be_chosen(): void
    {
        $response = $this->send($this->request('GET', '/api/users', ['authenticatedAs' => 3])->withQueryParams(['filter' => ['q' => 'bob']]));
        $bob = collect(json_decode((string) $response->getBody(), true)['data'])->firstWhere('id', '4');

        $this->assertTrue($bob['attributes']['refusesNewMessages']);
        // Still someone who can be written to, in conversations already going.
        $this->assertTrue($bob['attributes']['canMessage']);

        $this->assertFalse($this->userAttributes(3, 5)['refusesNewMessages']);
        $this->assertFalse($this->userAttributes(6, 4)['refusesNewMessages']);
    }

    #[Test]
    public function whether_someone_refuses_is_not_shown_to_those_who_cannot_message(): void
    {
        $response = $this->send($this->request('GET', '/api/users/4'));
        $this->assertArrayNotHasKey('refusesNewMessages', json_decode((string) $response->getBody(), true)['data']['attributes'] ?? []);
    }

    #[Test]
    public function the_preference_is_off_until_a_member_turns_it_on(): void
    {
        $this->assertFalse($this->userAttributes(3, 3)['preferences']['refuseNewMessages']);

        $response = $this->send($this->request('PATCH', '/api/users/3', [
            'authenticatedAs' => 3,
            'json' => ['data' => ['type' => 'users', 'id' => '3', 'attributes' => ['preferences' => ['refuseNewMessages' => true]]]],
        ]));
        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        [$status] = $this->sendMessage(5, [3]);
        $this->assertEquals(422, $status);
    }
}
