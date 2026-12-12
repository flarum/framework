<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialog_message_flags;

use Carbon\Carbon;
use Flarum\Audit\Testing\BuildsAuditRequests;
use Flarum\Audit\Testing\InteractsWithAuditLog;
use Flarum\Gdpr\Testing\InteractsWithGdpr;
use Flarum\Messages\Data\Messages;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\DialogMessageFlag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class IntegrationsTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use InteractsWithAuditLog;
    use BuildsAuditRequests;
    use InteractsWithGdpr;

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->tearDownAuditLog();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAuditLog();

        $this->extension('flarum-audit', 'flarum-gdpr', 'flarum-flags', 'flarum-messages');

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1],
            ],
            Dialog::class => [
                ['id' => 201, 'type' => 'group', 'first_message_id' => 301, 'last_message_id' => 303, 'last_message_at' => Carbon::now(), 'created_at' => Carbon::now()->subHour()],
            ],
            DialogMessage::class => [
                ['id' => 301, 'dialog_id' => 201, 'user_id' => 5, 'content' => '<t><p>Carol first</p></t>', 'number' => 1, 'created_at' => Carbon::now()->subMinutes(30)],
                ['id' => 302, 'dialog_id' => 201, 'user_id' => 4, 'content' => '<t><p>Bob second</p></t>', 'number' => 2, 'created_at' => Carbon::now()->subMinutes(20)],
                ['id' => 303, 'dialog_id' => 201, 'user_id' => 5, 'content' => '<t><p>Carol third</p></t>', 'number' => 3, 'created_at' => Carbon::now()->subMinutes(10)],
            ],
            'dialog_user' => [
                ['dialog_id' => 201, 'user_id' => 3, 'joined_at' => Carbon::now()->subHour()],
                ['dialog_id' => 201, 'user_id' => 4, 'joined_at' => Carbon::now()->subHour()],
                ['dialog_id' => 201, 'user_id' => 5, 'joined_at' => Carbon::now()->subHour()],
            ],
        ]);
    }

    protected function report(int $messageId, int $as): void
    {
        $this->sendSuccessfulRequest('POST', '/api/dialog-message-flags', [
            'json' => ['data' => [
                'type' => 'dialog-message-flags',
                'attributes' => ['reason' => 'inappropriate', 'includeContext' => true],
                'relationships' => ['message' => ['data' => ['type' => 'dialog-messages', 'id' => (string) $messageId]]],
            ]],
        ], 201, $as);
    }

    #[Test]
    public function reporting_and_dismissing_are_logged_without_what_was_said(): void
    {
        $this->report(302, 3);

        $this->assertLogExists('dialog.message_flagged', ['dialog_id' => 201, 'message_id' => 302, 'user_id' => 4], 3);

        $flagId = DialogMessageFlag::query()->value('id');
        $this->sendSuccessfulRequest('DELETE', "/api/dialog-message-flags/$flagId", [], 204);

        $this->assertLogExists('dialog.message_flags_dismissed', ['dialog_id' => 201, 'message_id' => 302, 'user_id' => 4]);
    }

    #[Test]
    public function erasing_a_member_removes_their_messages_from_the_copies_of_others_reports(): void
    {
        $this->report(302, 3);

        $this->assertEquals([301, 302, 303], array_column(DialogMessageFlag::query()->sole()->snapshot['messages'], 'id'));

        $this->gdprDataType(Messages::class, 5)->delete();

        $this->assertEquals([302], array_column(DialogMessageFlag::query()->sole()->snapshot['messages'], 'id'));
    }

    #[Test]
    public function erasing_removes_copies_of_messages_already_deleted_forever(): void
    {
        $this->report(302, 3);

        DialogMessage::query()->whereIn('id', [301, 303])->get()->each->delete();

        $this->gdprDataType(Messages::class, 5)->delete();

        $this->assertEquals([302], array_column(DialogMessageFlag::query()->sole()->snapshot['messages'], 'id'));
    }

    #[Test]
    public function erasing_the_author_resolves_the_reports_of_their_messages(): void
    {
        if ($this->database()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('flarum/testing turns off foreign keys on SQLite, and the database cascades the reports.');
        }

        $this->report(302, 3);

        $this->gdprDataType(Messages::class, 4)->delete();

        $this->assertEquals(0, DialogMessageFlag::query()->count());
    }
}
