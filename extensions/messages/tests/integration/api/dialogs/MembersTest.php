<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialogs;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\Testing\CapturesSentMail;
use Flarum\Messages\UserDialogState;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseInterface;

class MembersTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use CapturesSentMail;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages');

        $this->setting('flarum-messages.recipient_groups', '[10]');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1],
                ['id' => 6, 'username' => 'dave', 'email' => 'dave@machine.local', 'is_email_confirmed' => 1],
                ['id' => 7, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 8, 'username' => 'erin', 'email' => 'erin@machine.local', 'is_email_confirmed' => 1, 'preferences' => json_encode(['refuseNewMessages' => true])],
                // Unconfirmed, so only the Guest group's permissions: he can't send messages.
                ['id' => 9, 'username' => 'frank', 'email' => 'frank@machine.local', 'is_email_confirmed' => 0],
                ['id' => 10, 'username' => 'gina', 'email' => 'gina@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Helper', 'name_plural' => 'Helpers', 'is_hidden' => 0],
                ['id' => 11, 'name_singular' => 'Other', 'name_plural' => 'Others', 'is_hidden' => 0],
            ],
            'group_user' => [
                ['user_id' => 7, 'group_id' => Group::MODERATOR_ID],
                ['user_id' => 6, 'group_id' => 10],
                ['user_id' => 10, 'group_id' => 10],
            ],
            'group_permission' => [
                ['permission' => 'dialog.messageGroups', 'group_id' => Group::MEMBER_ID],
            ],
            Dialog::class => [
                ['id' => 90, 'type' => 'group', 'user_id' => 3, 'first_message_id' => 90, 'last_message_id' => 91, 'last_message_at' => Carbon::now()->subHour(), 'created_at' => Carbon::now()->subDay()],
                ['id' => 92, 'type' => 'direct', 'user_id' => 3, 'first_message_id' => 92, 'last_message_id' => 92, 'last_message_at' => Carbon::now()->subDay(), 'created_at' => Carbon::now()->subDay()],
                // Addressed to the Helpers as well as to alice and dave.
                ['id' => 94, 'type' => 'group', 'user_id' => 3, 'first_message_id' => 94, 'last_message_id' => 94, 'last_message_at' => Carbon::now()->subHour(), 'created_at' => Carbon::now()->subHour()],
                // With the admin in it.
                ['id' => 96, 'type' => 'group', 'user_id' => 3, 'first_message_id' => 196, 'last_message_id' => 196, 'last_message_at' => Carbon::now()->subHour(), 'created_at' => Carbon::now()->subHour()],
            ],
            DialogMessage::class => [
                ['id' => 90, 'dialog_id' => 90, 'user_id' => 3, 'content' => '<t><p>Hi all</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subDay()],
                ['id' => 91, 'dialog_id' => 90, 'user_id' => 5, 'content' => '<t><p>Hi alice</p></t>', 'number' => 2, 'created_at' => Carbon::now()->subHour()],
                ['id' => 92, 'dialog_id' => 92, 'user_id' => 3, 'content' => '<t><p>Hi bob</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subDay()],
                ['id' => 94, 'dialog_id' => 94, 'user_id' => 3, 'content' => '<t><p>Hi helpers</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subHour()],
                ['id' => 196, 'dialog_id' => 96, 'user_id' => 3, 'content' => '<t><p>Hi admin</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subHour()],
            ],
            'dialog_user' => [
                ['dialog_id' => 90, 'user_id' => 3, 'joined_at' => Carbon::now()->subDay(), 'last_read_message_id' => 91],
                ['dialog_id' => 90, 'user_id' => 4, 'joined_at' => Carbon::now()->subDay(), 'last_read_message_id' => 90],
                ['dialog_id' => 90, 'user_id' => 5, 'joined_at' => Carbon::now()->subDay(), 'last_read_message_id' => 91],
                ['dialog_id' => 90, 'user_id' => 7, 'joined_at' => Carbon::now()->subDay(), 'last_read_message_id' => 91],
                ['dialog_id' => 90, 'user_id' => 9, 'joined_at' => Carbon::now()->subDay(), 'last_read_message_id' => 91],
                ['dialog_id' => 92, 'user_id' => 3, 'joined_at' => Carbon::now()->subDay(), 'last_read_message_id' => 92],
                ['dialog_id' => 92, 'user_id' => 4, 'joined_at' => Carbon::now()->subDay()],
                ['dialog_id' => 94, 'user_id' => 3, 'joined_at' => Carbon::now()->subHour(), 'last_read_message_id' => 94],
                ['dialog_id' => 94, 'user_id' => 6, 'joined_at' => Carbon::now()->subHour()],
                ['dialog_id' => 96, 'user_id' => 3, 'joined_at' => Carbon::now()->subHour(), 'last_read_message_id' => 196],
                ['dialog_id' => 96, 'user_id' => 1, 'joined_at' => Carbon::now()->subHour()],
                ['dialog_id' => 96, 'user_id' => 4, 'joined_at' => Carbon::now()->subHour()],
                ['dialog_id' => 96, 'user_id' => 7, 'joined_at' => Carbon::now()->subHour()],
            ],
            'dialog_group' => [
                ['dialog_id' => 94, 'group_id' => 10],
            ],
        ]);
    }

    protected function allowedRepeatedQueries(): array
    {
        $grammar = $this->database()->getQueryGrammar();

        return [
            // An email job per recipient restores its recipient: separate jobs
            // on a queue, run within the request on the tests' sync queue.
            'from '.$grammar->wrapTable('users').' where '.$grammar->wrap('users.id').' = ? limit ?',
        ];
    }

    protected function add(int $dialogId, int $actor, array $users = [], array $groups = []): ResponseInterface
    {
        return $this->change('add-members', $dialogId, $actor, $users, $groups);
    }

    protected function remove(int $dialogId, int $actor, array $users = [], array $groups = []): ResponseInterface
    {
        return $this->change('remove-members', $dialogId, $actor, $users, $groups);
    }

    protected function change(string $action, int $dialogId, int $actor, array $users, array $groups): ResponseInterface
    {
        return $this->send($this->request('POST', "/api/dialogs/$dialogId/$action", [
            'authenticatedAs' => $actor,
            'json' => ['data' => ['attributes' => [
                'users' => array_map(fn ($id): array => ['id' => (string) $id], $users),
                'groups' => array_map(fn ($id): array => ['id' => (string) $id], $groups),
            ]]],
        ]));
    }

    protected function showStatus(int $dialogId, int $actor): int
    {
        return $this->send($this->request('GET', "/api/dialogs/$dialogId", ['authenticatedAs' => $actor]))->getStatusCode();
    }

    protected function dialog(int $dialogId, int $actor): array
    {
        $response = $this->send($this->request('GET', "/api/dialogs/$dialogId", ['authenticatedAs' => $actor]));

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['data'];
    }

    /** The stream, oldest first, with what was included alongside it. */
    protected function messages(int $dialogId, int $actor): array
    {
        $response = $this->send(
            $this->request('GET', '/api/dialog-messages', ['authenticatedAs' => $actor])->withQueryParams(['filter' => ['dialog' => (string) $dialogId]])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $body = json_decode((string) $response->getBody(), true);

        return [collect($body['data'])->sortBy('attributes.number')->values()->all(), $body['included'] ?? []];
    }

    protected function assertOk(ResponseInterface $response): array
    {
        $body = (string) $response->getBody();
        $this->assertEquals(200, $response->getStatusCode(), $body);

        return json_decode($body, true);
    }

    protected function assertRefused(int $status, ResponseInterface $response, ?string $pointer = null): void
    {
        $body = (string) $response->getBody();
        $this->assertEquals($status, $response->getStatusCode(), $body);

        if ($pointer) {
            $this->assertEquals($pointer, json_decode($body, true)['errors'][0]['source']['pointer'] ?? null, $body);
        }
    }

    #[Test]
    public function a_member_brings_someone_in_who_then_sees_the_whole_conversation(): void
    {
        $body = $this->assertOk($this->add(90, 4, users: [6]));

        $this->assertEquals('90', $body['data']['id']);
        $this->assertContains('6', array_column($body['data']['relationships']['users']['data'], 'id'));

        [$messages] = $this->messages(90, 6);
        $this->assertEquals([90, 91], array_slice(array_map(fn (array $m): int => (int) $m['id'], $messages), 0, 2));
    }

    #[Test]
    public function the_group_is_told_who_was_brought_in_and_by_whom(): void
    {
        $this->add(90, 4, users: [6, 10]);

        [$messages, $included] = $this->messages(90, 5);
        $notice = end($messages);

        $this->assertEquals('usersAdded', $notice['attributes']['type']);
        $this->assertEquals(['users' => [6, 10]], $notice['attributes']['eventData']);
        $this->assertEquals('4', $notice['relationships']['user']['data']['id']);
        $this->assertEqualsCanonicalizing(['6', '10'], array_column($notice['relationships']['eventUsers']['data'], 'id'));
        $this->assertContains('gina', array_column(array_column(array_filter($included, fn (array $i): bool => $i['type'] === 'users'), 'attributes'), 'username'));
        $this->assertEquals($notice['id'], (string) Dialog::query()->findOrFail(90)->last_message_id);
    }

    #[Test]
    public function being_brought_in_or_seeing_someone_brought_in_is_nothing_new_to_read(): void
    {
        $this->captureSentMail();

        $this->add(90, 4, users: [6]);

        // Carol had read everything: she still has.
        $this->assertSame(0, $this->dialog(90, 5)['attributes']['unreadCount']);
        // Dave has the conversation to read, but the notice isn't part of it.
        $this->assertSame(2, $this->dialog(90, 6)['attributes']['unreadCount']);

        $this->assertEquals(0, $this->emailsTo('carol@machine.local'));
        $this->assertEquals(0, $this->emailsTo('dave@machine.local'));
    }

    #[Test]
    public function bringing_someone_in_does_not_hold_up_the_next_message(): void
    {
        $this->assertOk($this->add(94, 3, users: [5]));

        $response = $this->send($this->request('POST', '/api/dialog-messages', [
            'authenticatedAs' => 3,
            'json' => ['data' => [
                'type' => 'dialog-messages',
                'attributes' => ['content' => 'Welcome, carol'],
                'relationships' => ['dialog' => ['data' => ['type' => 'dialogs', 'id' => '94']]],
            ]],
        ]));

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function bringing_people_in_counts_towards_how_many_a_member_may_reach_in_an_hour(): void
    {
        $this->prepareDatabase([
            DialogMessage::class => [
                ['id' => 95, 'dialog_id' => 90, 'user_id' => 4, 'type' => 'usersAdded', 'content' => json_encode(['users' => range(100, 119)]), 'number' => 3, 'created_at' => Carbon::now()->subMinutes(10)],
            ],
        ]);

        $this->assertRefused(429, $this->add(90, 4, users: [6]));
        $this->assertOk($this->add(90, 3, users: [6]));
    }

    #[Test]
    public function only_a_group_takes_more_people(): void
    {
        $this->assertRefused(403, $this->add(92, 3, users: [6]));
        $this->assertEquals(2, UserDialogState::query()->where('dialog_id', 92)->count());
    }

    #[Test]
    public function someone_outside_the_group_cannot_bring_anyone_in_or_learn_it_exists(): void
    {
        $this->assertRefused(404, $this->add(90, 6, users: [10]));
        $this->assertRefused(404, $this->add(999, 6, users: [10]));
    }

    #[Test]
    public function a_member_who_cannot_write_in_the_group_cannot_bring_anyone_in(): void
    {
        $this->assertRefused(403, $this->add(90, 9, users: [6]));
    }

    #[Test]
    public function nobody_is_brought_in_who_turns_new_conversations_away(): void
    {
        $this->assertRefused(422, $this->add(90, 4, users: [8]), '/data/attributes/users');
        $this->assertFalse(Dialog::query()->findOrFail(90)->users()->where('users.id', 8)->exists());
    }

    #[Test]
    public function unless_by_someone_who_may_message_users_who_cannot_reply(): void
    {
        $this->prepareDatabase(['group_permission' => [['permission' => 'dialog.messageUsersWithoutPermission', 'group_id' => Group::MODERATOR_ID]]]);

        $this->assertOk($this->add(90, 7, users: [8]));
    }

    #[Test]
    public function a_group_never_grows_past_the_recipient_limit(): void
    {
        // Alice and four others: four recipients, the most this forum allows.
        $this->setting('flarum-messages.max_recipients', '4');

        $this->assertRefused(422, $this->add(90, 3, users: [6]), '/data/attributes/users');
    }

    #[Test]
    public function only_people_who_exist_can_be_brought_in(): void
    {
        $this->assertRefused(422, $this->add(90, 3, users: [999]), '/data/attributes/users');
        $this->assertRefused(422, $this->add(90, 3), '/data/attributes/users');
    }

    #[Test]
    public function bringing_in_someone_already_there_changes_nothing(): void
    {
        $before = $this->database()->table('dialogs')->where('id', 90)->value('last_message_id');

        $this->assertOk($this->add(90, 3, users: [4]));

        $this->assertEquals($before, Dialog::query()->findOrFail(90)->last_message_id);
    }

    #[Test]
    public function someone_who_left_can_be_brought_back(): void
    {
        $this->send($this->request('POST', '/api/dialogs/90/leave', ['authenticatedAs' => 5]));
        $this->assertEquals(404, $this->showStatus(90, 5));

        $this->assertOk($this->add(90, 3, users: [5]));

        $this->assertEquals(200, $this->showStatus(90, 5));
    }

    #[Test]
    public function only_the_starter_or_a_moderator_brings_back_someone_who_left_or_was_taken_out(): void
    {
        $this->send($this->request('POST', '/api/dialogs/90/leave', ['authenticatedAs' => 5]));
        $this->assertOk($this->remove(90, 3, users: [4]));
        $this->assertOk($this->add(90, 3, users: [6]));

        // Dave is only a member.
        $this->assertRefused(422, $this->add(90, 6, users: [5]), '/data/attributes/users');
        $this->assertRefused(422, $this->add(90, 6, users: [4]), '/data/attributes/users');

        $this->assertOk($this->add(90, 7, users: [4]));
        $this->assertEquals(200, $this->showStatus(90, 4));
    }

    #[Test]
    public function members_who_cannot_start_conversations_cannot_bring_anyone_in(): void
    {
        // Someone allowed to has written: everyone may reply, frank included.
        $this->database()->table('dialogs')->where('id', 90)->update(['anyone_can_reply' => true]);

        $this->assertRefused(403, $this->add(90, 9, users: [6]));
    }

    #[Test]
    public function a_recipient_group_brought_in_counts_its_members_towards_the_hourly_reach(): void
    {
        $this->prepareDatabase([
            DialogMessage::class => [
                ['id' => 95, 'dialog_id' => 90, 'user_id' => 4, 'type' => 'usersAdded', 'content' => json_encode(['users' => range(100, 118)]), 'number' => 3, 'created_at' => Carbon::now()->subMinutes(10)],
            ],
        ]);

        // Nineteen reached; the Helpers are two more.
        $this->assertRefused(429, $this->add(90, 4, groups: [10]));
    }

    #[Test]
    public function someone_brought_in_is_emailed_about_the_next_message(): void
    {
        $this->captureSentMail();

        $this->assertOk($this->add(94, 3, users: [4]));

        $response = $this->send($this->request('POST', '/api/dialog-messages', [
            'authenticatedAs' => 6,
            'json' => ['data' => [
                'type' => 'dialog-messages',
                'attributes' => ['content' => 'Hi bob'],
                'relationships' => ['dialog' => ['data' => ['type' => 'dialogs', 'id' => '94']]],
            ]],
        ]));
        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());

        $this->assertEquals(1, $this->emailsTo('bob@machine.local'));
    }

    #[Test]
    public function someone_reading_along_through_a_group_cannot_make_themselves_a_member(): void
    {
        $this->assertRefused(422, $this->add(94, 10, users: [10]), '/data/attributes/users');
    }

    #[Test]
    public function a_hidden_group_is_neither_found_nor_taken_out_by_those_who_cannot_see_it(): void
    {
        $this->database()->table('groups')->where('id', 10)->update(['is_hidden' => true]);

        // As if it weren't there: the same answer as for any Group they can't address.
        $this->assertRefused(422, $this->add(94, 3, groups: [10]), '/data/attributes/groups');
        $this->assertRefused(422, $this->remove(94, 3, groups: [10]), '/data/attributes/groups');
        $this->assertEquals(200, $this->showStatus(94, 10));
    }

    #[Test]
    public function a_hidden_groups_id_is_not_shown_to_those_who_cannot_see_it(): void
    {
        $this->prepareDatabase([
            DialogMessage::class => [
                ['id' => 95, 'dialog_id' => 90, 'user_id' => 1, 'type' => 'groupsAdded', 'content' => '{"groups":[10]}', 'number' => 3, 'created_at' => Carbon::now()],
            ],
        ]);
        $this->database()->table('groups')->where('id', 10)->update(['is_hidden' => true]);

        [$messages] = $this->messages(90, 5);

        $this->assertEquals(['groups' => []], end($messages)['attributes']['eventData']);
    }

    #[Test]
    public function the_conversation_list_names_whom_its_latest_notices_name_without_a_query_each(): void
    {
        $dialogs = $messages = $members = [];

        foreach (range(200, 206) as $id) {
            $dialogs[] = ['id' => $id, 'type' => 'group', 'user_id' => 3, 'first_message_id' => $id * 10, 'last_message_id' => $id * 10 + 1, 'last_message_at' => Carbon::now(), 'created_at' => Carbon::now()->subHour()];
            $messages[] = ['id' => $id * 10, 'dialog_id' => $id, 'user_id' => 3, 'content' => '<t><p>Hi</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subHour()];
            $messages[] = $id % 2
                ? ['id' => $id * 10 + 1, 'dialog_id' => $id, 'user_id' => 3, 'type' => 'usersAdded', 'content' => '{"users":[6]}', 'number' => 2, 'created_at' => Carbon::now()]
                : ['id' => $id * 10 + 1, 'dialog_id' => $id, 'user_id' => 3, 'type' => 'groupsAdded', 'content' => '{"groups":[10]}', 'number' => 2, 'created_at' => Carbon::now()];
            $members[] = ['dialog_id' => $id, 'user_id' => 3, 'joined_at' => Carbon::now()->subHour()];
            $members[] = ['dialog_id' => $id, 'user_id' => 4, 'joined_at' => Carbon::now()->subHour()];
        }

        $this->prepareDatabase([Dialog::class => $dialogs, DialogMessage::class => $messages, 'dialog_user' => $members]);

        $response = $this->send($this->request('GET', '/api/dialogs', ['authenticatedAs' => 3])->withQueryParams([
            'include' => 'lastMessage.user,lastMessage.eventUsers,lastMessage.eventGroups,users.groups,groups',
        ]));
        $body = json_decode((string) $response->getBody(), true);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $notice = collect($body['included'])->first(fn ($item): bool => $item['type'] === 'dialog-messages' && $item['attributes']['type'] === 'usersAdded');
        $this->assertEquals(['6'], array_column($notice['relationships']['eventUsers']['data'], 'id'));
    }

    #[Test]
    public function someone_who_left_stays_out_when_a_group_they_are_in_is_brought_in(): void
    {
        $this->prepareDatabase(['group_user' => [['user_id' => 5, 'group_id' => 10]]]);
        $this->send($this->request('POST', '/api/dialogs/90/leave', ['authenticatedAs' => 5]));

        $this->assertOk($this->add(90, 3, groups: [10]));

        $this->assertEquals(404, $this->showStatus(90, 5));
        $this->assertEquals(200, $this->showStatus(90, 6));
    }

    #[Test]
    public function a_recipient_group_is_brought_in_and_the_group_is_told(): void
    {
        $body = $this->assertOk($this->add(90, 4, groups: [10]));

        $this->assertEquals(['10'], array_column($body['data']['relationships']['groups']['data'], 'id'));
        $this->assertEquals(200, $this->showStatus(90, 10));

        [$messages] = $this->messages(90, 5);
        $notice = end($messages);

        $this->assertEquals('groupsAdded', $notice['attributes']['type']);
        $this->assertEquals(['groups' => [10]], $notice['attributes']['eventData']);
        $this->assertEquals(['10'], array_column($notice['relationships']['eventGroups']['data'], 'id'));
    }

    #[Test]
    public function people_and_groups_brought_in_together_are_two_notices(): void
    {
        $this->assertOk($this->add(90, 4, users: [6], groups: [10]));

        [$messages] = $this->messages(90, 5);

        $this->assertEquals(['comment', 'comment', 'usersAdded', 'groupsAdded'], array_map(fn (array $m) => $m['attributes']['type'], $messages));
    }

    #[Test]
    public function only_groups_the_member_may_address_can_be_brought_in(): void
    {
        $this->assertRefused(422, $this->add(90, 4, groups: [11]), '/data/attributes/groups');
    }

    #[Test]
    public function and_only_by_members_who_may_message_groups(): void
    {
        $this->database()->table('group_permission')->where('permission', 'dialog.messageGroups')->delete();

        $this->assertRefused(403, $this->add(90, 4, groups: [10]));
    }

    #[Test]
    public function whoever_started_the_group_can_take_someone_out(): void
    {
        $body = $this->assertOk($this->remove(90, 3, users: [4]));

        $this->assertNotContains('4', array_column($body['data']['relationships']['users']['data'], 'id'));
        $this->assertEquals(404, $this->showStatus(90, 4));

        [$messages] = $this->messages(90, 5);
        $notice = end($messages);

        $this->assertEquals('usersRemoved', $notice['attributes']['type']);
        $this->assertEquals(['users' => [4]], $notice['attributes']['eventData']);
        $this->assertEquals('3', $notice['relationships']['user']['data']['id']);
        // What they wrote stays.
        $this->assertCount(3, $messages);
    }

    #[Test]
    public function the_member_taken_out_is_told_nothing_new_and_the_others_have_nothing_to_read(): void
    {
        $this->captureSentMail();

        $this->remove(90, 3, users: [4]);

        $this->assertSame(0, $this->dialog(90, 5)['attributes']['unreadCount']);
        $this->assertEquals(0, $this->emailsTo('bob@machine.local'));
        $this->assertEquals(0, $this->emailsTo('carol@machine.local'));
    }

    #[Test]
    public function other_members_cannot_take_anyone_out(): void
    {
        $this->assertRefused(403, $this->remove(90, 4, users: [5]));
        $this->assertEquals(200, $this->showStatus(90, 5));
    }

    #[Test]
    public function moderators_can_take_someone_out_of_a_group_they_are_in(): void
    {
        $this->assertOk($this->remove(90, 7, users: [3]));

        $this->assertEquals(404, $this->showStatus(90, 3));
    }

    #[Test]
    public function members_leave_rather_than_take_themselves_out(): void
    {
        $this->assertRefused(422, $this->remove(90, 3, users: [3]), '/data/attributes/users');
    }

    #[Test]
    public function only_members_can_be_taken_out(): void
    {
        $this->assertRefused(422, $this->remove(90, 3, users: [6]), '/data/attributes/users');
        $this->assertRefused(422, $this->remove(90, 3, groups: [10]), '/data/attributes/groups');
        $this->assertRefused(422, $this->remove(90, 3), '/data/attributes/users');
    }

    #[Test]
    public function someone_taken_out_stays_out_though_a_recipient_group_they_are_in_remains(): void
    {
        $this->assertOk($this->remove(94, 3, users: [6]));

        $this->assertEquals(404, $this->showStatus(94, 6));
        $this->assertEquals(200, $this->showStatus(94, 10));
    }

    #[Test]
    public function taking_out_a_recipient_group_takes_out_those_only_there_through_it(): void
    {
        $this->assertOk($this->remove(94, 3, groups: [10]));

        $this->assertEquals(404, $this->showStatus(94, 10));
        // Individually a member as well.
        $this->assertEquals(200, $this->showStatus(94, 6));

        [$messages] = $this->messages(94, 6);
        $notice = end($messages);

        $this->assertEquals('groupsRemoved', $notice['attributes']['type']);
        $this->assertEquals(['groups' => [10]], $notice['attributes']['eventData']);
    }

    #[Test]
    public function whoever_starts_a_group_can_take_people_out_of_it(): void
    {
        $response = $this->send($this->request('POST', '/api/dialog-messages', [
            'authenticatedAs' => 4,
            'json' => ['data' => ['type' => 'dialog-messages', 'attributes' => ['content' => 'Hi', 'users' => [['id' => 5], ['id' => 6]]]]],
        ]));
        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $dialogId = (int) json_decode((string) $response->getBody(), true)['data']['relationships']['dialog']['data']['id'];

        $this->assertEquals(4, Dialog::query()->findOrFail($dialogId)->user_id);
        $this->assertOk($this->remove($dialogId, 4, users: [5]));
        $this->assertRefused(403, $this->remove($dialogId, 6, users: [4]));
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function whoever_started_the_group_cannot_take_anyone_out_without_permission_to_send_messages(bool $anyoneCanReply): void
    {
        $this->app();
        // Only the Guest group's permissions, as for a suspended member.
        User::query()->whereKey(3)->update(['is_email_confirmed' => false]);
        Dialog::query()->whereKey([90, 94])->update(['anyone_can_reply' => $anyoneCanReply]);

        $attributes = $this->dialog(90, 3)['attributes'];
        $this->assertSame($anyoneCanReply, $attributes['canSendMessage']);
        $this->assertFalse($attributes['canRemoveMembers']);

        $this->assertRefused(403, $this->remove(90, 3, users: [4, 5, 7, 9]));
        $this->assertRefused(403, $this->remove(94, 3, groups: [10]));

        $this->assertEquals(204, $this->send($this->request('POST', '/api/dialogs/90/leave', ['authenticatedAs' => 3]))->getStatusCode());
        $this->assertEquals(200, $this->showStatus(90, 4));
        $this->assertEquals(200, $this->showStatus(94, 10));
    }

    #[Test]
    public function only_moderators_can_take_someone_out_when_members_may_not_send_messages(): void
    {
        $this->app();
        $this->database()->table('group_permission')->where('permission', 'dialog.sendMessage')->delete();

        $this->assertRefused(403, $this->remove(90, 3, users: [4]));
        $this->assertOk($this->remove(90, 7, users: [4]));
        $this->assertEquals(404, $this->showStatus(90, 4));
    }

    #[Test]
    public function whoever_started_the_group_cannot_take_an_administrator_out(): void
    {
        $this->assertRefused(422, $this->remove(96, 3, users: [1, 4]), '/data/attributes/users');

        $this->assertEquals(200, $this->showStatus(96, 1));
        $this->assertEquals(200, $this->showStatus(96, 4));
    }

    #[Test]
    public function the_refusal_does_not_name_a_role_hidden_from_the_starter(): void
    {
        $detail = function (): string {
            $response = $this->remove(96, 3, users: [1]);
            $this->assertRefused(422, $response, '/data/attributes/users');

            return json_decode((string) $response->getBody(), true)['errors'][0]['detail'];
        };

        $this->assertStringContainsString('administrators', $detail());

        $this->database()->table('groups')->where('id', Group::ADMINISTRATOR_ID)->update(['is_hidden' => true]);

        $this->assertEquals('Only a moderator can make this change to who is in the conversation.', $detail());
    }

    #[Test]
    public function nor_take_out_a_recipient_group_an_administrator_is_there_through(): void
    {
        $this->prepareDatabase(['group_user' => [['user_id' => 1, 'group_id' => 10]]]);

        $this->assertRefused(422, $this->remove(94, 3, groups: [10]), '/data/attributes/groups');
        $this->assertEquals(200, $this->showStatus(94, 1));
    }

    #[Test]
    public function a_recipient_group_can_go_when_its_administrators_are_in_the_conversation_anyway(): void
    {
        $this->prepareDatabase([
            'group_user' => [['user_id' => 1, 'group_id' => 10]],
            'dialog_user' => [['dialog_id' => 94, 'user_id' => 1, 'joined_at' => Carbon::now()->subHour()]],
        ]);

        $this->assertOk($this->remove(94, 3, groups: [10]));
        $this->assertEquals(200, $this->showStatus(94, 1));
    }

    #[Test]
    public function a_recipient_group_can_go_when_its_administrators_are_in_through_another_group_that_stays(): void
    {
        $this->prepareDatabase([
            'group_user' => [['user_id' => 1, 'group_id' => 10], ['user_id' => 1, 'group_id' => 11]],
            'dialog_group' => [['dialog_id' => 94, 'group_id' => 11]],
        ]);
        $this->setting('flarum-messages.recipient_groups', '[10,11]');

        $this->assertRefused(422, $this->remove(94, 3, groups: [10, 11]), '/data/attributes/groups');
        $this->assertEqualsCanonicalizing([10, 11], Dialog::query()->findOrFail(94)->groups()->pluck('groups.id')->map(fn ($id): int => (int) $id)->all());

        $this->assertOk($this->remove(94, 3, groups: [10]));
        $this->assertEquals(200, $this->showStatus(94, 1));
        $this->assertRefused(422, $this->remove(94, 3, groups: [11]), '/data/attributes/groups');
    }

    #[Test]
    public function a_hidden_recipient_group_keeps_its_administrators_in(): void
    {
        $this->prepareDatabase([
            'group_user' => [['user_id' => 1, 'group_id' => 10], ['user_id' => 1, 'group_id' => 11]],
            'dialog_group' => [['dialog_id' => 94, 'group_id' => 11]],
        ]);
        $this->database()->table('groups')->where('id', 11)->update(['is_hidden' => true]);

        $this->assertOk($this->remove(94, 3, groups: [10]));
        $this->assertEquals(200, $this->showStatus(94, 1));
    }

    #[Test]
    public function a_recipient_group_can_go_when_its_administrators_already_left(): void
    {
        $this->prepareDatabase([
            'group_user' => [['user_id' => 1, 'group_id' => 10]],
            'dialog_user' => [['dialog_id' => 94, 'user_id' => 1, 'joined_at' => Carbon::now()->subHour(), 'is_recipient' => false, 'left_at' => Carbon::now()->subMinute()]],
        ]);

        $this->assertOk($this->remove(94, 3, groups: [10]));
    }

    #[Test]
    public function whoever_started_the_group_cannot_take_out_the_administrators_group(): void
    {
        $this->setting('flarum-messages.recipient_groups', '[1,10]');
        $this->prepareDatabase(['dialog_group' => [['dialog_id' => 94, 'group_id' => Group::ADMINISTRATOR_ID]]]);

        $this->assertRefused(422, $this->remove(94, 3, groups: [Group::ADMINISTRATOR_ID]), '/data/attributes/groups');
        $this->assertEquals(200, $this->showStatus(94, 1));
    }

    #[Test]
    public function moderators_can_take_out_a_recipient_group_an_administrator_is_there_through(): void
    {
        $this->prepareDatabase([
            'group_user' => [['user_id' => 1, 'group_id' => 10]],
            'dialog_user' => [['dialog_id' => 94, 'user_id' => 7, 'joined_at' => Carbon::now()->subHour()]],
        ]);

        $this->assertOk($this->remove(94, 7, groups: [10]));
        $this->assertEquals(404, $this->showStatus(94, 1));
    }

    #[Test]
    public function moderators_can_take_an_administrator_out(): void
    {
        $this->assertOk($this->remove(96, 7, users: [1]));

        $this->assertNotContains(1, Dialog::query()->findOrFail(96)->users()->pluck('users.id')->map(fn ($id): int => (int) $id)->all());
    }

    #[Test]
    public function members_are_told_whether_they_may_take_administrators_out(): void
    {
        $this->assertFalse($this->dialog(96, 3)['attributes']['canRemoveAdministrators']);
        $this->assertTrue($this->dialog(96, 7)['attributes']['canRemoveAdministrators']);
        $this->assertTrue($this->dialog(96, 1)['attributes']['canRemoveAdministrators']);
        $this->assertArrayNotHasKey('canRemoveAdministrators', $this->dialog(96, 4)['attributes']);
    }

    #[Test]
    public function members_are_told_what_they_may_change(): void
    {
        $abilities = fn (int $dialogId, int $actor): array => array_intersect_key(
            $this->dialog($dialogId, $actor)['attributes'],
            ['canAddMembers' => true, 'canRemoveMembers' => true]
        );

        $this->assertEquals(['canAddMembers' => true, 'canRemoveMembers' => true], $abilities(90, 3));
        $this->assertEquals(['canAddMembers' => true, 'canRemoveMembers' => false], $abilities(90, 4));
        $this->assertEquals(['canAddMembers' => true, 'canRemoveMembers' => true], $abilities(90, 7));
        $this->assertEquals(['canAddMembers' => false, 'canRemoveMembers' => false], $abilities(90, 9));
        $this->assertEquals(['canAddMembers' => false, 'canRemoveMembers' => false], $abilities(92, 3));
    }

    #[Test]
    public function notices_written_directly_read_as_those_the_forum_posts(): void
    {
        // As an importer brings in another system's history.
        $this->prepareDatabase([
            DialogMessage::class => [
                ['id' => 95, 'dialog_id' => 90, 'user_id' => 3, 'type' => 'usersAdded', 'content' => '{"users":[6]}', 'number' => 3, 'created_at' => Carbon::now()],
                ['id' => 96, 'dialog_id' => 90, 'user_id' => 3, 'type' => 'groupsRemoved', 'content' => '{"groups":[10]}', 'number' => 4, 'created_at' => Carbon::now()],
            ],
        ]);

        [$messages] = $this->messages(90, 5);
        [$added, $removed] = array_slice($messages, -2);

        $this->assertEquals(['users' => [6]], $added['attributes']['eventData']);
        $this->assertEquals(['6'], array_column($added['relationships']['eventUsers']['data'], 'id'));
        $this->assertEquals(['groups' => [10]], $removed['attributes']['eventData']);
        $this->assertEquals(['10'], array_column($removed['relationships']['eventGroups']['data'], 'id'));
    }

    #[Test]
    public function a_guest_cannot_change_anything(): void
    {
        $response = $this->send($this->request('POST', '/api/dialogs/90/add-members', [
            'json' => ['data' => ['attributes' => ['users' => [['id' => '6']]]]],
        ]));

        $this->assertContains($response->getStatusCode(), [400, 401]);
    }
}
