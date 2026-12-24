<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration;

use Flarum\Extension\ExtensionManager;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * ExtensionManager::migrateDown() is what the admin panel's Purge button runs.
 * MySQL and MariaDB refuse to drop an index a foreign key has come to rely on.
 */
class PurgeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-messages');

        $this->app();
    }

    protected function tearDown(): void
    {
        // The rest of the suite needs the extension's schema back.
        $this->extensions()->migrate($this->extensions()->getExtension('flarum-messages'));

        // DDL implicitly commits the transaction the harness opened on MySQL and
        // MariaDB. Reconnect to reset Laravel's transaction counter, then open a
        // fresh transaction for the harness's tearDown to roll back.
        $db = $this->app()->getContainer()->make('db');
        $db->connection()->disconnect();
        $db->connection()->reconnect();
        $db->connection()->beginTransaction();

        parent::tearDown();
    }

    #[Test]
    public function purging_rolls_back_every_migration(): void
    {
        $this->assertTrue($this->database()->getSchemaBuilder()->hasTable('dialog_message_flags'));

        $this->extensions()->migrateDown($this->extensions()->getExtension('flarum-messages'));

        $this->assertPurged();
    }

    #[Test]
    public function a_purge_that_stopped_after_the_integrity_constraints_can_be_finished_after_re_enabling(): void
    {
        $extension = $this->extensions()->getExtension('flarum-messages');
        $migrations = $this->database()->table('migrations');

        // Hide the migrations older than the integrity constraints, so the purge
        // stops once it has rolled those back.
        $older = $migrations->clone()
            ->where('extension', 'flarum-messages')
            ->where('migration', '<', '2026_10_05_000001_add_integrity_constraints')
            ->orderBy('id')
            ->pluck('migration');
        $migrations->clone()->where('extension', 'flarum-messages')->whereIn('migration', $older)->delete();

        $this->extensions()->migrateDown($extension);

        $this->assertTrue($this->database()->getSchemaBuilder()->hasTable('dialog_messages'));
        $migrations->clone()->insert($older->map(fn (string $migration): array => ['migration' => $migration, 'extension' => 'flarum-messages'])->all());

        $this->extensions()->migrate($extension);
        $this->extensions()->migrateDown($extension);

        $this->assertPurged();
    }

    protected function assertPurged(): void
    {
        $schema = $this->database()->getSchemaBuilder();

        foreach (['dialogs', 'dialog_messages', 'dialog_user', 'dialog_message_likes', 'dialog_message_flags'] as $table) {
            $this->assertFalse($schema->hasTable($table), "$table is dropped");
        }

        $this->assertSame(0, $this->database()->table('migrations')->where('extension', 'flarum-messages')->count());
    }

    protected function extensions(): ExtensionManager
    {
        return $this->app()->getContainer()->make(ExtensionManager::class);
    }
}
