<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration;

use Carbon\Carbon;
use Flarum\Extension\ExtensionManager;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessage;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Test;

class PurgeTagsTest extends TestCase
{
    protected const string DROP_MIGRATION = '2026_12_28_000000_drop_tags_foreign_key_from_dialog_message_mentions_tag';
    protected const string ADD_MIGRATION = '2026_12_28_000001_add_tags_foreign_key_to_dialog_message_mentions_tag';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-messages');

        $this->prepareDatabase([
            User::class => [
                ['id' => 9001, 'username' => 'purge_tags_member'],
            ],
            Dialog::class => [
                ['id' => 9001, 'type' => 'direct'],
            ],
            DialogMessage::class => [
                ['id' => 9001, 'dialog_id' => 9001, 'user_id' => 9001, 'content' => 'About #general', 'number' => 1],
            ],
            Tag::class => [
                ['id' => 9001, 'name' => 'Announcements', 'slug' => 'purge-tags-announcements', 'created_at' => Carbon::now()->subHours(2)],
            ],
            'dialog_message_mentions_tag' => [
                ['dialog_message_id' => 9001, 'mentions_tag_id' => 9001, 'created_at' => Carbon::now()->subHour()],
                ['dialog_message_id' => 9001, 'mentions_tag_id' => 1, 'created_at' => Carbon::now()->subHour()],
            ],
        ]);

        $this->app();

        // The default tag, which a reinstalled Tags seeds again under the same id.
        $this->database()->table('tags')->where('id', 1)->update(['created_at' => Carbon::now()->subHours(2)]);
    }

    protected function tearDown(): void
    {
        // The rest of the suite needs the schema back.
        $this->extensions()->migrate($this->extensions()->getExtension('flarum-tags'));
        $this->extensions()->migrate($this->extensions()->getExtension('flarum-messages'));

        // DDL implicitly commits the transaction the harness opened on MySQL and
        // MariaDB, so the harness can't roll these back there.
        $db = $this->database();
        $db->table('dialog_message_mentions_tag')->where('dialog_message_id', 9001)->delete();
        $db->table('dialog_messages')->where('id', 9001)->delete();
        $db->table('dialogs')->where('id', 9001)->delete();
        $db->table('tags')->where('id', 9001)->delete();
        $db->table('users')->where('id', 9001)->delete();

        // Reconnect to reset Laravel's transaction counter, then open a fresh
        // transaction for the harness's tearDown to roll back.
        $db = $this->app()->getContainer()->make('db');
        $db->connection()->disconnect();
        $db->connection()->reconnect();
        $db->connection()->beginTransaction();

        parent::tearDown();
    }

    #[Test]
    public function purging_tags_drops_the_reference_to_its_table_first(): void
    {
        $this->assertTrue($this->referencesTags());

        $this->purgeTags();

        $schema = $this->database()->getSchemaBuilder();
        $this->assertFalse($schema->hasTable('tags'));
        $this->assertFalse($this->referencesTags());
        $this->assertSame(2, $this->database()->table('dialog_message_mentions_tag')->count());
        $this->assertContains(self::DROP_MIGRATION, $this->ranByMessages());
        $this->assertNotContains(self::ADD_MIGRATION, $this->ranByMessages());
    }

    #[Test]
    public function installing_tags_again_restores_the_reference_without_the_stale_mentions(): void
    {
        $this->purgeTags();

        $this->extensions()->migrate($this->extensions()->getExtension('flarum-tags'));
        $this->extensions()->migrate($this->extensions()->getExtension('flarum-messages'));

        $this->assertTrue($this->referencesTags());
        $this->assertContains(self::ADD_MIGRATION, $this->ranByMessages());
        $this->assertSame(0, $this->database()->table('dialog_message_mentions_tag')->count());
    }

    #[Test]
    public function mentions_of_a_tag_whose_id_was_given_to_a_newer_tag_are_removed(): void
    {
        $this->purgeTags();
        $this->extensions()->migrate($this->extensions()->getExtension('flarum-tags'));
        $this->database()->table('tags')->insert(['id' => 9001, 'name' => 'Other', 'slug' => 'purge-tags-other', 'created_at' => Carbon::now()]);

        $this->extensions()->migrate($this->extensions()->getExtension('flarum-messages'));

        $this->assertTrue($this->referencesTags());
        $this->assertSame(0, $this->database()->table('dialog_message_mentions_tag')->count());
    }

    #[Test]
    public function a_key_from_before_the_upgrade_is_replaced_by_one_that_purging_tags_removes(): void
    {
        $this->database()->getSchemaBuilder()->table('dialog_message_mentions_tag', function (Blueprint $table): void {
            $table->dropForeign(['mentions_tag_id']);
        });
        $this->database()->getSchemaBuilder()->table('dialog_message_mentions_tag', function (Blueprint $table): void {
            $table->foreign('mentions_tag_id', 'legacy_mentions_tag_foreign')->references('id')->on('tags')->cascadeOnDelete();
        });
        $this->database()->table('migrations')
            ->where('extension', 'flarum-messages')
            ->whereIn('migration', [self::DROP_MIGRATION, self::ADD_MIGRATION])
            ->delete();

        $this->extensions()->migrate($this->extensions()->getExtension('flarum-messages'));

        $this->assertContains(self::ADD_MIGRATION, $this->ranByMessages());
        $this->assertNotContains('legacy_mentions_tag_foreign', array_column($this->foreignKeys(), 'name'));
        $this->assertTrue($this->referencesTags());
        $this->assertSame(2, $this->database()->table('dialog_message_mentions_tag')->count());

        $this->purgeTags();

        $this->assertFalse($this->database()->getSchemaBuilder()->hasTable('tags'));
        $this->assertFalse($this->referencesTags());
    }

    protected function purgeTags(): void
    {
        $this->extensions()->migrateDown($this->extensions()->getExtension('flarum-tags'));
    }

    protected function foreignKeys(): array
    {
        return $this->database()->getSchemaBuilder()->getForeignKeys('dialog_message_mentions_tag');
    }

    protected function referencesTags(): bool
    {
        return in_array(['mentions_tag_id'], array_column($this->foreignKeys(), 'columns'), true);
    }

    /** @return string[] */
    protected function ranByMessages(): array
    {
        return $this->extensions()->getMigrator()->getRepository()->getRan('flarum-messages');
    }

    protected function extensions(): ExtensionManager
    {
        return $this->app()->getContainer()->make(ExtensionManager::class);
    }
}
