<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialog_message_flags;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\DialogMessageFlag;
use Flarum\Messages\DialogMessageFlag\Event\Dismissed;
use Flarum\Messages\MessageFlagCounts;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ModerateTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /** @var Dismissed[] */
    public static array $events = [];

    protected function setUp(): void
    {
        parent::setUp();

        self::$events = [];

        $this->extension('flarum-flags', 'flarum-messages');

        $this->extend(
            (new Extend\Event())
                ->listen(Dismissed::class, fn (Dismissed $event): Dismissed => self::$events[] = $event)
        );

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1],
                ['id' => 6, 'username' => 'mod', 'email' => 'mod@machine.local', 'is_email_confirmed' => 1],
                ['id' => 7, 'username' => 'reviewer', 'email' => 'reviewer@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Reviewer', 'name_plural' => 'Reviewers'],
            ],
            'group_user' => [
                ['user_id' => 6, 'group_id' => Group::MODERATOR_ID],
                ['user_id' => 7, 'group_id' => 10],
            ],
            'group_permission' => [
                ['group_id' => 10, 'permission' => 'dialog.viewFlags'],
            ],
            Dialog::class => [
                ['id' => 201, 'type' => 'group', 'first_message_id' => 301, 'last_message_id' => 303, 'last_message_at' => Carbon::now(), 'created_at' => Carbon::now()->subHour()],
            ],
            DialogMessage::class => [
                ['id' => 301, 'dialog_id' => 201, 'user_id' => 4, 'content' => '<t><p>First</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subMinutes(30)],
                ['id' => 302, 'dialog_id' => 201, 'user_id' => 5, 'content' => '<t><p>Second</p></t>', 'number' => 2, 'created_at' => Carbon::now()->subMinutes(20)],
                ['id' => 303, 'dialog_id' => 201, 'user_id' => 4, 'content' => '<t><p>Third</p></t>', 'number' => 3, 'created_at' => Carbon::now()->subMinutes(10)],
            ],
            'dialog_user' => [
                ['dialog_id' => 201, 'user_id' => 3, 'joined_at' => Carbon::now()->subHour()],
                ['dialog_id' => 201, 'user_id' => 4, 'joined_at' => Carbon::now()->subHour()],
                ['dialog_id' => 201, 'user_id' => 5, 'joined_at' => Carbon::now()->subHour()],
            ],
            // Alice and carol both report bob's first message; alice his third too.
            DialogMessageFlag::class => [
                ['id' => 1, 'dialog_message_id' => 301, 'user_id' => 3, 'reason' => 'inappropriate', 'snapshot' => $this->snapshot([[301, 4, 'First', true], [302, 5, 'Second', false]]), 'excerpt' => 'First', 'created_at' => Carbon::now()->subMinutes(5)],
                ['id' => 2, 'dialog_message_id' => 301, 'user_id' => 5, 'reason' => 'spam', 'snapshot' => $this->snapshot([[301, 4, 'First', true]]), 'excerpt' => 'First', 'created_at' => Carbon::now()->subMinutes(4)],
                ['id' => 3, 'dialog_message_id' => 303, 'user_id' => 3, 'reason' => 'other', 'reason_detail' => 'Rude', 'snapshot' => $this->snapshot([[303, 4, 'Third', true]]), 'excerpt' => 'Third', 'created_at' => Carbon::now()->subMinutes(3)],
            ],
        ]);
    }

    /** @param list<array{int, int, string, bool}> $messages */
    protected function snapshot(array $messages): string
    {
        return json_encode(['messages' => array_map(fn (array $message): array => [
            'id' => $message[0],
            'number' => $message[0] - 300,
            'userId' => $message[1],
            'createdAt' => Carbon::now()->toIso8601String(),
            'editedAt' => null,
            'contentHtml' => "<p>{$message[2]}</p>",
            'reported' => $message[3],
        ], $messages)]);
    }

    protected function get(string $path, int $as, array $query = []): array
    {
        $response = $this->send($this->request('GET', $path, ['authenticatedAs' => $as])->withQueryParams($query));

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    #[Test]
    public function admins_list_one_entry_per_reported_message(): void
    {
        [$status, $body] = $this->get('/api/dialog-message-flags', 1);

        $this->assertEquals(200, $status, json_encode($body));
        $this->assertCount(2, $body['data']);
        $this->assertEqualsCanonicalizing(
            ['301', '303'],
            array_map(fn (array $flag) => $flag['relationships']['message']['data']['id'] ?? null, $body['data'])
        );
        $this->assertArrayNotHasKey('messages', $body['data'][0]['attributes'], 'Not the copies, which only the report itself shows.');
        $this->assertNotEmpty($body['data'][0]['attributes']['excerpt']);
    }

    #[Test]
    public function the_list_is_newest_first_each_message_by_its_latest_report(): void
    {
        [, $body] = $this->get('/api/dialog-message-flags', 1);

        $this->assertEquals(['3', '2'], array_column($body['data'], 'id'));
    }

    #[Test]
    public function the_list_marks_reports_seen_only_for_those_who_read_them(): void
    {
        $this->get('/api/dialog-message-flags', 6);

        $this->assertNull(User::query()->find(6)->read_flags_at, "Flags' marker for flagged posts too.");
    }

    #[Test]
    public function many_reports_load_together(): void
    {
        $users = $messages = $flags = [];

        foreach (range(20, 27) as $i) {
            $users[] = ['id' => $i, 'username' => "user$i", 'email' => "user$i@machine.local", 'is_email_confirmed' => 1];
        }

        foreach (range(0, 5) as $i) {
            $messages[] = ['id' => 310 + $i, 'dialog_id' => 201, 'user_id' => 20 + $i, 'content' => "<t><p>M$i</p></t>", 'number' => 10 + $i, 'created_at' => Carbon::now()->subMinutes(9 - $i)];
            $flags[] = ['id' => 10 + $i, 'dialog_message_id' => 310 + $i, 'user_id' => 21 + $i, 'reason' => 'spam', 'snapshot' => $this->snapshot([[310 + $i, 20 + $i, "M$i", true]]), 'excerpt' => "M$i", 'created_at' => Carbon::now()->subMinutes(2)];
            $flags[] = ['id' => 20 + $i, 'dialog_message_id' => 310, 'user_id' => 22 + $i, 'reason' => 'spam', 'snapshot' => $this->snapshot([[310, 20, 'M0', true], [311 + $i, 21 + $i, 'X', false]]), 'excerpt' => 'M0', 'created_at' => Carbon::now()->subMinute()];
        }

        $this->prepareDatabase([User::class => $users, DialogMessage::class => $messages, DialogMessageFlag::class => array_values(array_filter($flags, fn (array $flag): bool => $flag['id'] !== 20))]);

        [$status, $body] = $this->get('/api/dialog-message-flags', 1);
        $this->assertEquals(200, $status, json_encode($body));
        $this->assertCount(8, $body['data']);

        [$status, $body] = $this->get('/api/dialog-message-flags/10', 1);
        $this->assertEquals(200, $status, json_encode($body));
        $this->assertCount(6, $body['data']['relationships']['reports']['data']);
    }

    #[Test]
    public function a_group_given_the_permission_lists_them_too(): void
    {
        [$status, $body] = $this->get('/api/dialog-message-flags', 7);

        $this->assertEquals(200, $status);
        $this->assertCount(2, $body['data']);
    }

    #[Test]
    public function moderators_and_members_get_none_by_default(): void
    {
        foreach ([6, 3] as $userId) {
            [$status, $body] = $this->get('/api/dialog-message-flags', $userId);

            $this->assertEquals(200, $status);
            $this->assertEquals([], $body['data']);
            $this->assertEquals(404, $this->get('/api/dialog-message-flags/1', $userId)[0]);
        }
    }

    #[Test]
    public function a_report_shows_its_copy_every_report_of_the_message_and_whose_it_is(): void
    {
        [$status, $body] = $this->get('/api/dialog-message-flags/1', 7);

        $this->assertEquals(200, $status, json_encode($body));
        $this->assertEquals([301, 302], array_column($body['data']['attributes']['messages'], 'id'));
        $this->assertEquals(['1', '2'], array_column($body['data']['relationships']['reports']['data'], 'id'));
        $this->assertEquals('4', $body['data']['relationships']['author']['data']['id']);
        $this->assertEqualsCanonicalizing(['4', '5'], array_column($body['data']['relationships']['snapshotUsers']['data'], 'id'));

        $included = array_map(fn (array $resource) => $resource['type'], $body['included']);
        $this->assertNotContains('dialog-messages', $included);
        $this->assertNotContains('dialogs', $included);
    }

    #[Test]
    public function a_report_never_lets_its_reader_into_the_conversation(): void
    {
        $this->assertEquals(404, $this->get('/api/dialog-messages/301', 7)[0]);
        $this->assertEquals(404, $this->get('/api/dialogs/201', 7)[0]);
        $this->assertEquals(404, $this->get('/api/dialog-messages/301', 1)[0]);
    }

    #[Test]
    public function dismissing_a_report_dismisses_every_report_of_the_message(): void
    {
        $response = $this->send($this->request('DELETE', '/api/dialog-message-flags/2', ['authenticatedAs' => 7]));

        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals([3], DialogMessageFlag::query()->pluck('id')->all());
        $this->assertCount(1, self::$events);
        $this->assertEquals([301, 201, 4, 2], [self::$events[0]->messageId, self::$events[0]->dialogId, self::$events[0]->authorId, self::$events[0]->count]);
    }

    #[Test]
    public function only_those_who_can_read_reports_can_dismiss_them(): void
    {
        foreach ([3, 4, 6] as $userId) {
            $response = $this->send($this->request('DELETE', '/api/dialog-message-flags/1', ['authenticatedAs' => $userId]));

            $this->assertEquals(404, $response->getStatusCode());
        }

        $this->assertEquals(3, DialogMessageFlag::query()->count());
    }

    #[Test]
    public function reports_cannot_be_changed(): void
    {
        $response = $this->send($this->request('PATCH', '/api/dialog-message-flags/1', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'dialog-message-flags', 'id' => '1', 'attributes' => ['reason' => 'spam']]],
        ]));

        $this->assertContains($response->getStatusCode(), [403, 404, 405]);
        $this->assertEquals('inappropriate', DialogMessageFlag::query()->find(1)->reason);
    }

    #[Test]
    public function the_counts_are_of_reported_messages_and_only_for_those_who_can_read_them(): void
    {
        [, $forum] = $this->get('/api', 7);
        $this->assertTrue($forum['data']['attributes']['canViewMessageFlags']);
        $this->assertEquals(2, $forum['data']['attributes']['messageFlagCount']);

        [, $user] = $this->get('/api/users/7', 7);
        $this->assertEquals(2, $user['data']['attributes']['newMessageFlagCount']);

        [, $forum] = $this->get('/api', 6);
        $this->assertFalse($forum['data']['attributes']['canViewMessageFlags']);
        $this->assertArrayNotHasKey('messageFlagCount', $forum['data']['attributes']);

        [, $user] = $this->get('/api/users/6', 6);
        $this->assertArrayNotHasKey('newMessageFlagCount', $user['data']['attributes']);
    }

    #[Test]
    public function opening_the_list_marks_the_reports_seen(): void
    {
        $this->get('/api/dialog-message-flags', 7);

        [, $user] = $this->get('/api/users/7', 7);
        $this->assertEquals(0, $user['data']['attributes']['newMessageFlagCount']);
    }

    #[Test]
    public function realtime_tells_only_those_who_can_read_reports_their_counts(): void
    {
        $this->app();

        $signals = MessageFlagCounts::signals(new Dismissed(301, 201, 4, 2, User::query()->find(1)));

        $this->assertEqualsCanonicalizing([1, 7], array_keys($signals));
        $this->assertEquals(['messageFlagCount' => 2, 'newMessageFlagCount' => 2], $signals[7]);
    }
}
