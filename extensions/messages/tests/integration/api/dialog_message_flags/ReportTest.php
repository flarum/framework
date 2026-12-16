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
use Flarum\Messages\DialogMessageFlag\Event\Created;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ReportTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /** @var Created[] */
    public static array $events = [];

    protected function setUp(): void
    {
        parent::setUp();

        self::$events = [];

        $this->extension('flarum-flags', 'flarum-messages');

        $this->extend(
            (new Extend\Event())
                ->listen(Created::class, fn (Created $event) => self::$events[] = $event)
        );

        // Fifteen messages between alice and bob: number 5 deleted, 9 a notice.
        $messages = [];

        foreach (range(1, 15) as $number) {
            $messages[] = [
                'id' => 300 + $number,
                'dialog_id' => 201,
                'user_id' => $number % 2 ? 4 : 3,
                'type' => $number === 9 ? 'renamed' : 'comment',
                'content' => $number === 9 ? '{"name":"Chat"}' : "<t><p>Message $number</p></t>",
                'number' => $number,
                'hidden_at' => $number === 5 ? Carbon::now() : null,
                'hidden_user_id' => $number === 5 ? 4 : null,
                'created_at' => Carbon::now()->subMinutes(60 - $number),
            ];
        }

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1],
            ],
            Dialog::class => [
                ['id' => 201, 'type' => 'direct', 'first_message_id' => 301, 'last_message_id' => 315, 'last_message_at' => Carbon::now(), 'created_at' => Carbon::now()->subHour()],
            ],
            DialogMessage::class => $messages,
            'dialog_user' => [
                ['dialog_id' => 201, 'user_id' => 3, 'joined_at' => Carbon::now()->subHour()],
                ['dialog_id' => 201, 'user_id' => 4, 'joined_at' => Carbon::now()->subHour()],
            ],
        ]);
    }

    protected function report(int $messageId, int $as, array $attributes = ['reason' => 'inappropriate']): array
    {
        return $this->post($as, [
            'type' => 'dialog-message-flags',
            'attributes' => $attributes,
            'relationships' => ['message' => ['data' => ['type' => 'dialog-messages', 'id' => (string) $messageId]]],
        ]);
    }

    protected function post(int $as, array $data): array
    {
        $response = $this->send($this->request('POST', '/api/dialog-message-flags', [
            'authenticatedAs' => $as,
            'json' => ['data' => $data],
        ]));

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    /** @return list<array<string, mixed>> */
    protected function snapshot(int $messageId, int $reporterId): array
    {
        return DialogMessageFlag::query()->where('dialog_message_id', $messageId)->where('user_id', $reporterId)->firstOrFail()->snapshot['messages'];
    }

    #[Test]
    public function a_member_can_report_a_message_in_their_conversation(): void
    {
        [$status, $body] = $this->report(307, 3, ['reason' => 'inappropriate', 'reasonDetail' => 'Not OK']);

        $this->assertEquals(201, $status, json_encode($body));

        $flag = DialogMessageFlag::query()->sole();
        $this->assertEquals([307, 3, 'inappropriate', 'Not OK'], [$flag->dialog_message_id, $flag->user_id, $flag->reason, $flag->reason_detail]);
        $this->assertCount(1, self::$events);
    }

    #[Test]
    public function without_consent_the_report_holds_only_the_reported_message(): void
    {
        $this->report(307, 3);

        $snapshot = $this->snapshot(307, 3);

        $this->assertCount(1, $snapshot);
        $this->assertEquals(307, $snapshot[0]['id']);
        $this->assertEquals(4, $snapshot[0]['userId']);
        $this->assertTrue($snapshot[0]['reported']);
        $this->assertStringContainsString('Message 7', $snapshot[0]['contentHtml']);
    }

    #[Test]
    public function with_consent_it_holds_five_messages_either_side_leaving_out_notices_and_deleted_ones(): void
    {
        $this->report(307, 3, ['reason' => 'spam', 'includeContext' => true]);

        $snapshot = $this->snapshot(307, 3);

        $this->assertEquals([1, 2, 3, 4, 6, 7, 8, 10, 11, 12, 13], array_column($snapshot, 'number'));
        $this->assertEquals([307], array_column(array_filter($snapshot, fn ($message) => $message['reported']), 'id'));
    }

    #[Test]
    public function the_context_stops_at_five_messages_either_side(): void
    {
        $this->report(308, 4, ['reason' => 'spam', 'includeContext' => true]);

        $this->assertEquals([2, 3, 4, 6, 7, 8, 10, 11, 12, 13, 14], array_column($this->snapshot(308, 4), 'number'));
    }

    #[Test]
    public function the_copy_keeps_what_the_message_said_when_it_was_reported(): void
    {
        $this->report(307, 3);

        DialogMessage::query()->whereKey(307)->update(['content' => '<t><p>Nothing to see</p></t>']);

        $this->assertStringContainsString('Message 7', $this->snapshot(307, 3)[0]['contentHtml']);
    }

    #[Test]
    public function reporting_again_replaces_the_earlier_report(): void
    {
        $this->report(307, 3, ['reason' => 'spam']);
        [$status] = $this->report(307, 3, ['reason' => 'inappropriate', 'includeContext' => true]);

        $this->assertEquals(201, $status);
        $flag = DialogMessageFlag::query()->sole();
        $this->assertEquals('inappropriate', $flag->reason);
        $this->assertCount(11, $flag->snapshot['messages']);
        $this->assertCount(2, self::$events, 'Readers hear of the new report.');
    }

    #[Test]
    public function a_replacement_report_keeps_nothing_it_leaves_out(): void
    {
        $this->report(307, 3, ['reason' => 'spam', 'reasonDetail' => 'Pills']);
        $this->report(307, 3, ['reasonDetail' => 'Threats']);

        $flag = DialogMessageFlag::query()->sole();
        $this->assertEquals([null, 'Threats'], [$flag->reason, $flag->reason_detail]);

        $this->report(307, 3, ['reason' => 'inappropriate']);

        $flag = DialogMessageFlag::query()->sole();
        $this->assertEquals(['inappropriate', null], [$flag->reason, $flag->reason_detail]);
    }

    #[Test]
    public function a_report_for_another_reason_without_details_points_at_the_details_first(): void
    {
        [$status, $body] = $this->report(307, 3, ['reason' => null, 'reasonDetail' => '']);

        $this->assertEquals(422, $status, json_encode($body));
        $this->assertEquals('/data/attributes/reasonDetail', $body['errors'][0]['source']['pointer']);
    }

    #[Test]
    public function a_report_needs_a_message(): void
    {
        [$status, $body] = $this->post(3, ['type' => 'dialog-message-flags', 'attributes' => ['reason' => 'spam']]);
        $this->assertEquals(422, $status, json_encode($body));

        [$status, $body] = $this->post(3, ['type' => 'dialog-message-flags', 'attributes' => ['reason' => 'spam'], 'relationships' => ['message' => ['data' => null]]]);
        $this->assertContains($status, [403, 422], json_encode($body));

        $this->assertEquals(0, DialogMessageFlag::query()->count());
    }

    #[Test]
    public function the_excerpt_is_what_the_message_says_without_scripts_word_by_word(): void
    {
        $this->extend(
            (new Extend\Formatter())
                ->configure(function ($config) {
                    $config->BBCodes->addCustom('[hl]{TEXT}[/hl]', '<b>{TEXT}</b><script>window.loaded = true;</script>');
                    $config->BBCodes->addCustom('[ln]{TEXT}[/ln]', '<p>{TEXT}</p>');
                })
        );

        $this->database()->table('dialog_messages')->where('id', 307)->update(['content' => '<r>Look: <HL><s>[hl]</s>here<e>[/hl]</e></HL><LN><s>[ln]</s>one<e>[/ln]</e></LN><LN><s>[ln]</s>two<e>[/ln]</e></LN></r>']);

        $this->report(307, 3);

        $flag = DialogMessageFlag::query()->sole();
        $this->assertStringContainsString('<script>', $flag->snapshot['messages'][0]['contentHtml']);
        $this->assertEquals('Look: here one two', $flag->excerpt);
    }

    #[Test]
    public function someone_outside_the_conversation_cannot_report_its_messages(): void
    {
        [$status] = $this->report(307, 5);

        $this->assertEquals(404, $status);
        $this->assertEquals(0, DialogMessageFlag::query()->count());
    }

    #[Test]
    public function an_admin_outside_the_conversation_cannot_report_its_messages_either(): void
    {
        [$status] = $this->report(307, 1);

        $this->assertEquals(404, $status);
        $this->assertEquals(0, DialogMessageFlag::query()->count());
    }

    #[Test]
    public function a_member_cannot_report_their_own_message(): void
    {
        [$status] = $this->report(308, 3);

        $this->assertEquals(403, $status);
    }

    #[Test]
    public function a_notice_cannot_be_reported(): void
    {
        [$status] = $this->report(309, 3);

        $this->assertEquals(403, $status);
    }

    #[Test]
    public function a_deleted_message_cannot_be_reported(): void
    {
        [$status] = $this->report(305, 3);

        $this->assertEquals(403, $status);
    }

    #[Test]
    public function members_need_the_permission_to_report(): void
    {
        $this->database()->table('group_permission')->where('permission', 'dialog.flagMessages')->delete();

        [$status] = $this->report(307, 3);

        $this->assertEquals(403, $status);
    }

    #[Test]
    public function a_reason_is_required(): void
    {
        [$status] = $this->report(307, 3, []);

        $this->assertEquals(422, $status);
    }

    #[Test]
    public function members_are_told_which_messages_they_can_report(): void
    {
        $response = $this->send($this->request('GET', '/api/dialog-messages', [
            'authenticatedAs' => 3,
            'query' => ['filter' => ['dialog' => 201]],
        ]));

        $this->assertEquals(200, $response->getStatusCode());

        $canFlag = [];

        foreach (json_decode((string) $response->getBody(), true)['data'] as $message) {
            $canFlag[$message['id']] = $message['attributes']['canFlag'];
        }

        $this->assertTrue($canFlag['307']);
        $this->assertFalse($canFlag['308'], 'Their own.');
        $this->assertFalse($canFlag['309'], 'A notice.');
        $this->assertFalse($canFlag['305'], 'Deleted.');
    }

    #[Test]
    public function deleting_the_message_for_good_resolves_its_reports(): void
    {
        if ($this->database()->getDriverName() === 'sqlite') {
            $this->markTestSkipped('flarum/testing turns off foreign keys on SQLite, and the database cascades the reports.');
        }

        $this->report(307, 3);

        DialogMessage::query()->findOrFail(307)->delete();

        $this->assertEquals(0, DialogMessageFlag::query()->count());
    }

    #[Test]
    public function members_can_report_by_default(): void
    {
        $this->assertTrue(
            $this->database()->table('group_permission')->where('permission', 'dialog.flagMessages')->where('group_id', Group::MEMBER_ID)->exists()
        );
        $this->assertFalse(
            $this->database()->table('group_permission')->where('permission', 'dialog.viewFlags')->exists(),
            'Reports are for admins until a group is given them.'
        );
    }
}
