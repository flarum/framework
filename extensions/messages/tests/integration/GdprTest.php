<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration;

use Carbon\Carbon;
use Flarum\Gdpr\Testing\InteractsWithGdpr;
use Flarum\Messages\Data\Messages;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\UserDialogState;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

/**
 * Private messages are personal data. With flarum/gdpr enabled they are part
 * of a member's export, their addresses go when the member is anonymised, and
 * they go entirely when the member is erased.
 */
class GdprTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use InteractsWithGdpr;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages', 'flarum-gdpr');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'alice'],
                ['id' => 4, 'username' => 'bob'],
            ],
            Dialog::class => [
                ['id' => 102, 'type' => 'direct', 'first_message_id' => 102, 'last_message_id' => 103, 'last_message_at' => Carbon::now()],
            ],
            DialogMessage::class => [
                ['id' => 102, 'dialog_id' => 102, 'user_id' => 4, 'content' => 'Hi Alice', 'number' => 1, 'ip_address' => '203.0.113.9'],
                ['id' => 103, 'dialog_id' => 102, 'user_id' => 3, 'content' => 'Hi Bob', 'number' => 2, 'ip_address' => '198.51.100.7'],
            ],
            'dialog_user' => [
                ['dialog_id' => 102, 'user_id' => 3, 'joined_at' => Carbon::now(), 'last_read_message_id' => 103],
                ['dialog_id' => 102, 'user_id' => 4, 'joined_at' => Carbon::now(), 'last_read_message_id' => 103, 'last_read_at' => Carbon::now()],
            ],
        ]);
    }

    #[Test]
    public function is_listed_among_the_data_types(): void
    {
        $response = $this->send($this->request('GET', '/api/gdpr-datatypes', ['authenticatedAs' => 1]));

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertContains(Messages::class, array_column(json_decode($response->getBody()->getContents(), true)['data'], 'id'));
    }

    #[Test]
    public function exports_only_the_members_own_messages(): void
    {
        $export = $this->gdprDataType(Messages::class, 4)->export();

        $this->assertCount(1, $export);
        $this->assertArrayHasKey('messages/message-102.json', $export[0]);
        $this->assertStringContainsString('Hi Alice', $export[0]['messages/message-102.json']);
    }

    #[Test]
    public function exports_every_message_once_when_many_share_a_timestamp(): void
    {
        $now = Carbon::now();

        foreach (array_chunk(range(1001, 4000), 100) as $ids) {
            $this->database()->table('dialog_messages')->insert(array_map(fn (int $id): array => [
                'id' => $id, 'dialog_id' => 102, 'user_id' => 4, 'content' => 'Hi', 'number' => $id, 'created_at' => $now,
            ], $ids));
        }

        $this->assertEqualsCanonicalizing(
            array_map(fn (int $id): string => "messages/message-$id.json", [102, ...range(1001, 4000)]),
            array_map(array_key_first(...), $this->gdprDataType(Messages::class, 4)->export())
        );
    }

    #[Test]
    public function anonymising_removes_the_members_addresses_and_keeps_the_rest(): void
    {
        $this->gdprDataType(Messages::class, 4)->anonymize();

        $this->assertNull(DialogMessage::find(102)->ip_address);
        $this->assertEquals('203.0.113.9', '203.0.113.9');
        $this->assertEquals('198.51.100.7', DialogMessage::find(103)->ip_address, "The other member's address is not theirs to anonymise.");
        $this->assertEquals('Hi Alice', DialogMessage::find(102)->content);
    }

    // Anonymising resets preferences, so read positions would be shared even after an opt-out.
    #[Test]
    public function anonymising_forgets_how_far_the_member_read(): void
    {
        $this->database()->table('users')->where('id', 4)->update(['marked_all_dialogs_read_id' => 103]);

        $this->gdprDataType(Messages::class, 4)->anonymize();

        $this->assertEquals(0, UserDialogState::query()->where('dialog_id', 102)->where('user_id', 4)->value('last_read_message_id'));
        $this->assertNull(UserDialogState::query()->where('dialog_id', 102)->where('user_id', 4)->value('last_read_at'));
        $this->assertEquals(103, UserDialogState::query()->where('dialog_id', 102)->where('user_id', 3)->value('last_read_message_id'), "The other member's is not theirs.");
        $this->assertEquals(0, User::query()->whereKey(4)->value('marked_all_dialogs_read_id'));
    }

    #[Test]
    public function an_anonymised_member_is_not_counted_among_those_who_could_read(): void
    {
        $this->database()->table('users')->where('id', 4)->update(['anonymized' => true]);

        $response = $this->send($this->request('GET', '/api/dialog-messages', ['authenticatedAs' => 3])->withQueryParams(['filter' => ['dialog' => '102']]));
        $dialog = collect(json_decode((string) $response->getBody(), true)['included'] ?? [])->firstWhere('type', 'dialogs');

        $this->assertSame(0, $dialog['attributes']['readReceipts']['members']);
    }

    #[Test]
    public function erasing_removes_the_members_messages_and_repairs_the_dialog(): void
    {
        $this->gdprDataType(Messages::class, 4)->delete();

        $this->assertNull(DialogMessage::find(102));
        $this->assertNotNull(DialogMessage::find(103));
        $this->assertEquals(103, Dialog::find(102)->first_message_id);
    }

    #[Test]
    public function erasing_removes_every_message_of_a_member_with_thousands(): void
    {
        $this->prepareDatabase([
            Dialog::class => [
                ['id' => 103, 'type' => 'direct', 'first_message_id' => 3500, 'last_message_id' => 3509, 'last_message_at' => Carbon::now()],
            ],
        ]);

        $message = fn (int $id, int $dialogId, int $number): array => [
            'id' => $id, 'dialog_id' => $dialogId, 'user_id' => 4, 'content' => 'Hi', 'number' => $number, 'created_at' => Carbon::now(),
        ];
        $rows = [
            ...array_map(fn (int $i): array => $message(1000 + $i, 102, 3 + $i), range(0, 2499)),
            ...array_map(fn (int $i): array => $message(3500 + $i, 103, 1 + $i), range(0, 9)),
        ];

        foreach (array_chunk($rows, 100) as $chunk) {
            $this->database()->table('dialog_messages')->insert($chunk);
        }

        $this->database()->table('dialogs')->where('id', 102)->update(['last_message_id' => 3499, 'last_message_user_id' => 4]);

        $this->gdprDataType(Messages::class, 4)->delete();

        $this->assertEquals(0, DialogMessage::query()->where('user_id', 4)->count());
        $this->assertEquals([103], DialogMessage::query()->pluck('id')->all(), "The other member's message is not theirs to erase.");

        $dialog = Dialog::find(102);
        $this->assertEquals([103, 103, 3], [$dialog->first_message_id, $dialog->last_message_id, $dialog->last_message_user_id]);
        $this->assertNull(Dialog::find(103), 'Nothing is left in it.');
    }

    #[Test]
    public function erasing_removes_the_notifications_about_the_members_messages_at_once(): void
    {
        $this->prepareDatabase([
            DialogMessage::class => [
                ['id' => 104, 'dialog_id' => 102, 'user_id' => 4, 'content' => 'Still there?', 'number' => 3],
            ],
            'notifications' => [
                ['id' => 1, 'user_id' => 4, 'from_user_id' => 3, 'type' => 'messageLiked', 'subject_id' => 102, 'created_at' => Carbon::now()],
                ['id' => 2, 'user_id' => 4, 'from_user_id' => 3, 'type' => 'messageLiked', 'subject_id' => 104, 'created_at' => Carbon::now()],
                ['id' => 3, 'user_id' => 3, 'from_user_id' => 4, 'type' => 'messageLiked', 'subject_id' => 103, 'created_at' => Carbon::now()],
            ],
        ]);

        $deletes = 0;
        $this->database()->listen(function ($query) use (&$deletes): void {
            if (str_starts_with(strtolower($query->sql), 'delete from') && str_contains($query->sql, 'notifications')) {
                $deletes++;
            }
        });

        $this->gdprDataType(Messages::class, 4)->delete();

        $this->assertEquals([3], $this->database()->table('notifications')->pluck('id')->all());
        $this->assertEquals(1, $deletes, 'One statement for all of their messages, not one per message.');
    }
}
