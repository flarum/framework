<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialog_messages;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\DialogMessageThrottler;
use Flarum\Messages\UserDialogState;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Sending is rate limited the way posting is: a member can't fire off messages
 * back to back, and can't open conversations with everyone on the forum in one
 * sitting. Without this, a new account could send unlimited emails, carrying
 * whatever it liked, to every user ID, from the forum's own address.
 */
class ThrottleTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'alice'],
                ['id' => 4, 'username' => 'bob'],
                ['id' => 5, 'username' => 'carol'],
            ],
            Dialog::class => [
                ['id' => 102, 'type' => 'direct'],
            ],
            DialogMessage::class => [
                ['id' => 102, 'dialog_id' => 102, 'user_id' => 4, 'content' => 'Hi', 'number' => 1, 'created_at' => Carbon::now()->subHour()],
            ],
            'dialog_user' => [
                ['dialog_id' => 102, 'user_id' => 3, 'joined_at' => Carbon::now()->subHour()],
                ['dialog_id' => 102, 'user_id' => 4, 'joined_at' => Carbon::now()->subHour()],
            ],
        ]);
    }

    private function post(int $as, array $attributes, ?int $dialogId = null)
    {
        $data = ['type' => 'dialog-messages', 'attributes' => $attributes];

        if ($dialogId) {
            $data['relationships'] = ['dialog' => ['data' => ['type' => 'dialogs', 'id' => (string) $dialogId]]];
        }

        return $this->send(
            $this->request('POST', '/api/dialog-messages', ['authenticatedAs' => $as, 'json' => ['data' => $data]])
        );
    }

    #[Test]
    public function a_message_straight_after_another_is_throttled(): void
    {
        $this->assertEquals(201, $this->post(3, ['content' => 'One'], 102)->getStatusCode());
        $this->assertEquals(429, $this->post(3, ['content' => 'Two'], 102)->getStatusCode());
    }

    #[Test]
    public function a_message_after_the_timeout_is_not(): void
    {
        $this->prepareDatabase([
            DialogMessage::class => [
                ['id' => 103, 'dialog_id' => 102, 'user_id' => 3, 'content' => 'Earlier', 'number' => 2, 'created_at' => Carbon::now()->subSeconds(DialogMessageThrottler::$timeout + 1)],
            ],
        ]);

        $this->assertEquals(201, $this->post(3, ['content' => 'Later'], 102)->getStatusCode());
    }

    #[Test]
    public function leaving_a_group_does_not_hold_up_the_next_message(): void
    {
        $this->prepareDatabase([
            Dialog::class => [['id' => 110, 'type' => 'group']],
            DialogMessage::class => [
                ['id' => 110, 'dialog_id' => 110, 'user_id' => 3, 'type' => 'userLeft', 'content' => '{}', 'number' => 1, 'created_at' => Carbon::now()],
            ],
        ]);

        $this->assertEquals(201, $this->post(3, ['content' => 'Hi bob'], 102)->getStatusCode());
    }

    #[Test]
    public function opening_too_many_conversations_in_an_hour_is_throttled_but_replying_is_not(): void
    {
        // Carol has started the hour's allowance of conversations already, each
        // long enough ago not to trip the per-message timeout.
        $dialogs = [];
        $messages = [];
        $members = [];

        for ($i = 0; $i < DialogMessageThrottler::$newDialogsPerHour; $i++) {
            $id = 200 + $i;
            $dialogs[] = ['id' => $id, 'type' => 'direct', 'created_at' => Carbon::now()->subMinutes(30)];
            $messages[] = ['id' => $id, 'dialog_id' => $id, 'user_id' => 5, 'content' => "Hello $i", 'number' => 1, 'created_at' => Carbon::now()->subMinutes(30)];
            $members[] = ['dialog_id' => $id, 'user_id' => 5, 'joined_at' => Carbon::now()->subMinutes(30)];
            $members[] = ['dialog_id' => $id, 'user_id' => 4, 'joined_at' => Carbon::now()->subMinutes(30)];
        }

        $this->prepareDatabase([Dialog::class => $dialogs, DialogMessage::class => $messages, 'dialog_user' => $members]);

        $this->assertEquals(429, $this->post(5, ['content' => 'One more', 'users' => [['id' => 3]]])->getStatusCode());

        // The limit is on new conversations, not on talking in existing ones.
        $this->assertEquals(201, $this->post(5, ['content' => 'Still here'], 200)->getStatusCode());
    }

    #[Test]
    public function a_group_counts_as_a_new_conversation_even_with_someone_already_talked_to(): void
    {
        $dialogs = [];
        $messages = [];
        $members = [];

        // Carol's hour's allowance, every one of them with bob.
        for ($i = 0; $i < DialogMessageThrottler::$newDialogsPerHour; $i++) {
            $id = 200 + $i;
            $dialogs[] = ['id' => $id, 'type' => 'direct', 'created_at' => Carbon::now()->subMinutes(30)];
            $messages[] = ['id' => $id, 'dialog_id' => $id, 'user_id' => 5, 'content' => "Hello $i", 'number' => 1, 'created_at' => Carbon::now()->subMinutes(30)];
            $members[] = ['dialog_id' => $id, 'user_id' => 5, 'joined_at' => Carbon::now()->subMinutes(30)];
            $members[] = ['dialog_id' => $id, 'user_id' => 4, 'joined_at' => Carbon::now()->subMinutes(30)];
        }

        $this->prepareDatabase([Dialog::class => $dialogs, DialogMessage::class => $messages, 'dialog_user' => $members]);

        // Bob first: the pair already talk, but a group is new all the same.
        $this->assertEquals(429, $this->post(5, ['content' => 'Hi both', 'users' => [['id' => 4], ['id' => 3]]])->getStatusCode());
    }

    #[Test]
    public function being_added_to_conversations_others_opened_uses_none_of_the_allowance(): void
    {
        $dialogs = $messages = $members = [];

        // Bob has opened the hour's allowance of conversations, all with carol.
        for ($i = 0; $i < DialogMessageThrottler::$newDialogsPerHour; $i++) {
            $id = 200 + $i;
            $dialogs[] = ['id' => $id, 'type' => 'group', 'created_at' => Carbon::now()->subMinutes(30)];
            $messages[] = ['id' => $id, 'dialog_id' => $id, 'user_id' => 4, 'content' => "Hello $i", 'number' => 1, 'created_at' => Carbon::now()->subMinutes(30)];
            $members[] = ['dialog_id' => $id, 'user_id' => 4, 'joined_at' => Carbon::now()->subMinutes(30)];
            $members[] = ['dialog_id' => $id, 'user_id' => 5, 'joined_at' => Carbon::now()->subMinutes(30)];
        }

        $this->prepareDatabase([Dialog::class => $dialogs, DialogMessage::class => $messages, 'dialog_user' => $members]);

        $this->assertEquals(201, $this->post(5, ['content' => 'Hi alice', 'users' => [['id' => 3]]])->getStatusCode());
    }

    #[Test]
    public function reaching_too_many_new_people_in_an_hour_is_throttled_however_few_the_conversations(): void
    {
        $users = $members = [];

        // Two groups carol opened half an hour ago, reaching the hour's
        // allowance of people between them.
        foreach (range(1, DialogMessageThrottler::$newRecipientsPerHour) as $i) {
            $users[] = ['id' => 100 + $i, 'username' => "member$i"];
            $members[] = ['dialog_id' => $i % 2 ? 300 : 301, 'user_id' => 100 + $i, 'joined_at' => Carbon::now()->subMinutes(30)];
        }

        foreach ([300, 301] as $id) {
            $members[] = ['dialog_id' => $id, 'user_id' => 5, 'joined_at' => Carbon::now()->subMinutes(30)];
        }

        $this->prepareDatabase([
            User::class => $users,
            Dialog::class => [
                ['id' => 300, 'type' => 'group', 'created_at' => Carbon::now()->subMinutes(30)],
                ['id' => 301, 'type' => 'group', 'created_at' => Carbon::now()->subMinutes(30)],
            ],
            DialogMessage::class => [
                ['id' => 300, 'dialog_id' => 300, 'user_id' => 5, 'content' => 'Hi all', 'number' => 1, 'created_at' => Carbon::now()->subMinutes(30)],
                ['id' => 301, 'dialog_id' => 301, 'user_id' => 5, 'content' => 'Hi all', 'number' => 1, 'created_at' => Carbon::now()->subMinutes(30)],
            ],
            'dialog_user' => $members,
        ]);

        $this->assertEquals(429, $this->post(5, ['content' => 'Hi both', 'users' => [['id' => 3], ['id' => 4]]])->getStatusCode());
    }

    /**
     * @return array<string, array{string, array<string, mixed>, int}>
     */
    public static function dottedKeys(): array
    {
        $open = '/api/dialog-messages';
        $add = '/api/dialogs/300/add-members';
        $users = ['data' => ['attributes' => ['content' => 'Hi', 'users' => [['id' => 5]]]]];
        $groups = ['data' => ['attributes' => ['content' => 'Hi', 'groups' => [['id' => 4]]]]];

        return [
            'opening a conversation' => [$open, $users, 429],
            'opening a conversation, naming another' => [$open, $users + ['data.relationships.dialog.data.id' => '102'], 429],
            'opening a conversation, naming no users' => [$open, $users + ['data.attributes.users' => []], 429],
            'opening a conversation with a Group' => [$open, $groups, 429],
            'opening a conversation with a Group, naming none' => [$open, $groups + ['data.attributes.groups' => []], 429],
            'adding to a group' => [$add, $users, 429],
            'adding to a group, naming no users' => [$add, $users + ['data.attributes.users' => []], 429],
            'adding a Group to a group' => [$add, $groups, 429],
            'adding a Group to a group, naming none' => [$add, $groups + ['data.attributes.groups' => []], 429],
            'adding to a group, the users only in a dotted key' => [$add, ['data' => [], 'data.attributes' => ['users' => [['id' => 5]]]], 422],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[Test]
    #[DataProvider('dottedKeys')]
    public function dotted_keys_do_not_get_around_the_hourly_limits(string $path, array $body, int $status): void
    {
        $this->setting('flarum-messages.recipient_groups', '[4]');

        // Alice opened a group with the hour's allowance of people.
        $this->prepareDatabase([
            Dialog::class => [
                ['id' => 300, 'type' => 'group', 'user_id' => 3, 'created_at' => Carbon::now()->subMinutes(30), 'recipient_count' => DialogMessageThrottler::$newRecipientsPerHour],
            ],
            DialogMessage::class => [
                ['id' => 300, 'dialog_id' => 300, 'user_id' => 3, 'content' => 'Hi all', 'number' => 1, 'created_at' => Carbon::now()->subMinutes(30)],
            ],
            'dialog_user' => [
                ['dialog_id' => 300, 'user_id' => 3, 'joined_at' => Carbon::now()->subMinutes(30)],
            ],
            'group_user' => [
                ['user_id' => 4, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['permission' => 'dialog.messageGroups', 'group_id' => Group::MEMBER_ID],
            ],
        ]);

        $response = $this->send($this->request('POST', $path, ['authenticatedAs' => 3, 'json' => $body]));

        $this->assertEquals($status, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(1, UserDialogState::query()->where('dialog_id', '>', 102)->count());
    }

    #[Test]
    public function a_member_allowed_to_send_without_throttling_is_not_throttled(): void
    {
        $this->prepareDatabase([
            'group_permission' => [
                ['permission' => 'dialog.sendMessageWithoutThrottle', 'group_id' => Group::MEMBER_ID],
            ],
        ]);

        $this->assertEquals(201, $this->post(3, ['content' => 'One'], 102)->getStatusCode());
        $this->assertEquals(201, $this->post(3, ['content' => 'Two'], 102)->getStatusCode());
    }

    #[Test]
    public function other_endpoints_are_not_touched(): void
    {
        $this->assertEquals(201, $this->post(3, ['content' => 'One'], 102)->getStatusCode());

        $response = $this->send($this->request('GET', '/api/dialogs', ['authenticatedAs' => 3]));

        $this->assertEquals(200, $response->getStatusCode());
    }
}
