<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration;

use Carbon\Carbon;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\UserDialogState;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Schema\Builder;
use PHPUnit\Framework\Attributes\Test;

/**
 * On upgrade, whoever wrote a conversation's opening message is taken to have
 * started it, and those who left a group stay out of it.
 */
class DialogStarterMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-messages');

        $at = Carbon::now()->subDay();

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'alice', 'email' => 'alice@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1],
            ],
            Dialog::class => [
                ['id' => 301, 'type' => 'group', 'first_message_id' => 301, 'created_at' => $at],
                ['id' => 302, 'type' => 'direct', 'first_message_id' => 303, 'created_at' => $at],
                // Its opening message deleted: carol's reply is the oldest left.
                ['id' => 303, 'type' => 'group', 'first_message_id' => 305, 'created_at' => $at],
            ],
            DialogMessage::class => [
                ['id' => 301, 'dialog_id' => 301, 'user_id' => 4, 'content' => '<t><p>Hi</p></t>', 'number' => 1, 'created_at' => $at],
                ['id' => 302, 'dialog_id' => 301, 'user_id' => 3, 'content' => '<t><p>Hi</p></t>', 'number' => 2, 'created_at' => $at],
                ['id' => 303, 'dialog_id' => 302, 'user_id' => 3, 'content' => '<t><p>Hi</p></t>', 'number' => 1, 'created_at' => $at],
                ['id' => 304, 'dialog_id' => 301, 'user_id' => 3, 'type' => 'userLeft', 'content' => '{}', 'number' => 3, 'created_at' => $at],
                ['id' => 305, 'dialog_id' => 303, 'user_id' => 5, 'content' => '<t><p>Hi</p></t>', 'number' => 2, 'created_at' => $at],
            ],
            // Alice left 301 without a recipient Group: her row went with her.
            'dialog_user' => [
                ['dialog_id' => 301, 'user_id' => 4, 'joined_at' => $at],
            ],
        ]);
    }

    protected function migrate(): void
    {
        $migration = include __DIR__.'/../../migrations/2026_12_01_000001_record_dialog_starters_and_leavers.php';

        /** @var Builder $schema */
        $schema = $this->app()->getContainer()->make('db')->getSchemaBuilder();

        $migration['up']($schema);
    }

    #[Test]
    public function the_opening_messages_author_started_the_conversation(): void
    {
        $this->migrate();

        $this->assertSame([301 => 4, 302 => 3], Dialog::query()->whereIn('id', [301, 302])->orderBy('id')->pluck('user_id', 'id')->all());
    }

    #[Test]
    public function nobody_started_one_whose_opening_message_is_gone(): void
    {
        $this->migrate();

        $this->assertNull(Dialog::query()->findOrFail(303)->user_id);
    }

    #[Test]
    public function those_who_left_are_recorded_as_having_left(): void
    {
        $this->migrate();

        $row = UserDialogState::query()->where('dialog_id', 301)->where('user_id', 3)->firstOrFail();

        $this->assertNotNull($row->left_at);
        $this->assertFalse((bool) $row->is_recipient);
        // Run twice, nothing is doubled.
        $this->migrate();
        $this->assertSame(1, UserDialogState::query()->where('dialog_id', 301)->where('user_id', 3)->count());
    }
}
