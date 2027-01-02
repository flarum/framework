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
use Flarum\Gdpr\Testing\InteractsWithGdpr;
use Flarum\Group\Group;
use Flarum\Messages\Data\Messages;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\DialogMessageFlag;
use Flarum\Messages\DialogMessageFlag\Event\Dismissed;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * A group conversation goes when the last member leaves, but not from under the
 * reports of its messages: it stays, seen by nobody, until they are resolved.
 */
class DesertedDialogTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use InteractsWithGdpr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-messages');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Helper', 'name_plural' => 'Helpers'],
            ],
            Dialog::class => [
                ['id' => 201, 'type' => 'group', 'user_id' => 4, 'first_message_id' => 301, 'last_message_id' => 303, 'last_message_at' => Carbon::now(), 'created_at' => Carbon::now()->subHour()],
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
            DialogMessageFlag::class => [
                ['id' => 1, 'dialog_message_id' => 301, 'user_id' => 3, 'reason' => 'spam', 'snapshot' => $this->snapshot(301, 'First'), 'excerpt' => 'First', 'created_at' => Carbon::now()->subMinutes(5)],
                ['id' => 2, 'dialog_message_id' => 303, 'user_id' => 5, 'reason' => 'spam', 'snapshot' => $this->snapshot(303, 'Third'), 'excerpt' => 'Third', 'created_at' => Carbon::now()->subMinutes(4)],
            ],
        ]);
    }

    protected function snapshot(int $id, string $content, int $authorId = 4): string
    {
        return json_encode(['messages' => [[
            'id' => $id,
            'number' => $id - 300,
            'userId' => $authorId,
            'createdAt' => Carbon::now()->toIso8601String(),
            'editedAt' => null,
            'contentHtml' => "<p>$content</p>",
            'reported' => true,
        ]]]);
    }

    protected function statusOf(string $method, string $path, int $as, array $attributes = []): int
    {
        return $this->send($this->request($method, "/api/$path", [
            'authenticatedAs' => $as,
            'json' => ['data' => ['attributes' => $attributes]],
        ]))->getStatusCode();
    }

    protected function everyoneLeaves(): void
    {
        foreach ([3, 5, 4] as $userId) {
            $this->assertEquals(204, $this->statusOf('POST', 'dialogs/201/leave', $userId));
        }
    }

    /** As flarum/gdpr's job does: each data type, then the account. */
    protected function erase(int $userId): void
    {
        $messages = $this->gdprDataType(Messages::class, $userId);
        $messages->delete();
        (fn () => $this->user->delete())->call($messages);
    }

    protected function assertKept(): void
    {
        $this->assertTrue(Dialog::query()->whereKey(201)->exists());
        $this->assertTrue(DialogMessage::query()->whereKey(302)->exists());
    }

    protected function assertGone(): void
    {
        $this->assertFalse(Dialog::query()->whereKey(201)->exists());
        $this->assertFalse(DialogMessage::query()->where('dialog_id', 201)->exists());
        $this->assertEquals(0, DialogMessageFlag::query()->count());
    }

    #[Test]
    public function reports_outlive_the_last_member_leaving_in_a_conversation_nobody_sees(): void
    {
        $this->everyoneLeaves();

        $this->assertKept();
        $this->assertEquals(2, DialogMessageFlag::query()->count());

        foreach ([1, 3, 4, 5] as $userId) {
            $this->assertEquals(404, $this->statusOf('GET', 'dialogs/201', $userId));
            $this->assertEquals(404, $this->statusOf('GET', 'dialog-messages/301', $userId));
        }

        $response = $this->send($this->request('GET', '/api/dialog-message-flags/1', ['authenticatedAs' => 1]));
        $report = json_decode((string) $response->getBody(), true)['data'];

        $this->assertEquals('<p>First</p>', $report['attributes']['messages'][0]['contentHtml']);
        $this->assertEquals('4', $report['relationships']['author']['data']['id']);
    }

    #[Test]
    public function whoever_started_it_cannot_get_rid_of_reports_by_taking_everyone_out(): void
    {
        $this->assertEquals(200, $this->statusOf('POST', 'dialogs/201/remove-members', 4, ['users' => [['id' => '3'], ['id' => '5']]]));
        $this->assertEquals(204, $this->statusOf('POST', 'dialogs/201/leave', 4));

        $this->assertKept();
        $this->assertEquals(2, DialogMessageFlag::query()->count());
    }

    #[Test]
    public function dismissing_the_last_report_takes_the_deserted_conversation_with_it(): void
    {
        $this->everyoneLeaves();

        $this->assertEquals(204, $this->statusOf('DELETE', 'dialog-message-flags/1', 1));
        $this->assertKept();

        $this->assertEquals(204, $this->statusOf('DELETE', 'dialog-message-flags/2', 1));
        $this->assertGone();
    }

    #[Test]
    public function dismissing_reports_leaves_a_conversation_someone_is_still_in(): void
    {
        $this->app();
        $this->database()->table('dialog_group')->insert(['dialog_id' => 201, 'group_id' => 10]);

        $this->everyoneLeaves();
        $this->statusOf('DELETE', 'dialog-message-flags/1', 1);
        $this->statusOf('DELETE', 'dialog-message-flags/2', 1);

        $this->assertEquals(0, DialogMessageFlag::query()->count());
        $this->assertKept();
    }

    #[Test]
    public function the_deserted_conversation_goes_when_its_last_reporter_deletes_their_account(): void
    {
        $this->everyoneLeaves();

        User::query()->findOrFail(3)->delete();
        $this->assertKept();

        User::query()->findOrFail(5)->delete();
        $this->assertGone();
    }

    #[Test]
    public function every_conversation_a_reporter_was_keeping_goes_with_their_account(): void
    {
        $this->app();
        DialogMessageFlag::query()->whereKey(2)->update(['user_id' => 3]);

        // Bob is still in these, one either side of the deserted one.
        foreach ([101 => 401, 901 => 402] as $dialogId => $messageId) {
            Dialog::query()->insert(['id' => $dialogId, 'type' => 'group', 'created_at' => Carbon::now()]);
            DialogMessage::query()->insert(['id' => $messageId, 'dialog_id' => $dialogId, 'user_id' => 4, 'content' => '<t><p>Other</p></t>', 'number' => 1, 'created_at' => Carbon::now()]);
            $this->database()->table('dialog_user')->insert(['dialog_id' => $dialogId, 'user_id' => 4, 'joined_at' => Carbon::now()]);
            DialogMessageFlag::query()->insert(['dialog_message_id' => $messageId, 'user_id' => 3, 'snapshot' => $this->snapshot($messageId, 'Other'), 'excerpt' => 'Other', 'created_at' => Carbon::now()]);
        }

        $this->everyoneLeaves();

        User::query()->findOrFail(3)->delete();

        $this->assertGone();
        $this->assertEquals(2, Dialog::query()->whereKey([101, 901])->count());
    }

    #[Test]
    public function the_conversation_goes_with_the_account_of_a_reporter_who_was_its_last_member(): void
    {
        $this->app();
        DialogMessageFlag::query()->whereKey(2)->delete();

        $this->statusOf('POST', 'dialogs/201/leave', 4);
        $this->statusOf('POST', 'dialogs/201/leave', 5);

        User::query()->findOrFail(3)->delete();

        $this->assertGone();
    }

    #[Test]
    public function erasing_the_reported_member_takes_the_deserted_conversation_with_their_messages(): void
    {
        $this->extension('flarum-gdpr');

        $this->everyoneLeaves();

        // One of carol's is reported too: erasing bob isn't enough yet.
        DialogMessageFlag::query()->insert(['dialog_message_id' => 302, 'user_id' => 3, 'snapshot' => $this->snapshot(302, 'Second', 5), 'excerpt' => 'Second', 'created_at' => Carbon::now()]);

        $this->erase(4);
        $this->assertKept();
        $this->assertEquals([302], array_column(DialogMessageFlag::query()->sole()->snapshot['messages'], 'id'));

        $this->erase(5);
        $this->assertGone();
    }

    #[Test]
    public function erasing_the_reported_member_takes_what_others_wrote_there_too(): void
    {
        $this->extension('flarum-gdpr');

        $this->everyoneLeaves();

        $this->erase(4);

        $this->assertGone();
    }

    #[Test]
    public function the_conversation_goes_when_the_reported_member_was_its_last_and_is_erased(): void
    {
        $this->extension('flarum-gdpr');

        $this->statusOf('POST', 'dialogs/201/leave', 3);
        $this->statusOf('POST', 'dialogs/201/leave', 5);

        $this->erase(4);

        $this->assertGone();
    }

    #[Test]
    public function a_failure_in_what_follows_a_dismissal_leaves_no_conversation_behind(): void
    {
        $this->extend((new Extend\Event())->listen(Dismissed::class, fn (): never => throw new RuntimeException('Broken listener')));

        $this->everyoneLeaves();
        DialogMessageFlag::query()->whereKey(2)->delete();

        $this->assertEquals(500, $this->statusOf('DELETE', 'dialog-message-flags/1', 1));

        $this->assertGone();
    }

    #[Test]
    public function without_reports_it_goes_as_the_last_member_leaves(): void
    {
        $this->app();
        DialogMessageFlag::query()->delete();

        $this->everyoneLeaves();

        $this->assertGone();
    }
}
