<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Nicknames\Tests\integration;

use Flarum\Extension\ExtensionManager;
use Flarum\Testing\integration\TestCase;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Test;

/**
 * ExtensionManager::migrateDown() is what the admin panel's Purge button runs.
 */
class PurgeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-nicknames');

        $this->app();
    }

    protected function tearDown(): void
    {
        // The rest of the suite needs the extension's schema back.
        $this->extensions()->migrate($this->extensions()->getExtension('flarum-nicknames'));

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
        $this->assertTrue($this->database()->getSchemaBuilder()->hasColumn('users', 'nickname'));

        $this->extensions()->migrateDown($this->extensions()->getExtension('flarum-nicknames'));

        $this->assertFalse($this->database()->getSchemaBuilder()->hasColumn('users', 'nickname'));

        $this->assertSame(0, $this->database()->table('migrations')->where('extension', 'flarum-nicknames')->count());
    }

    #[Test]
    public function purging_drops_a_nickname_index_with_another_name(): void
    {
        $schema = $this->database()->getSchemaBuilder();

        $schema->table('users', function (Blueprint $table): void {
            $table->dropIndex(['nickname']);
        });
        $schema->table('users', function (Blueprint $table): void {
            $table->index('nickname', 'custom_nickname_index');
        });

        $this->extensions()->migrateDown($this->extensions()->getExtension('flarum-nicknames'));

        $this->assertFalse($schema->hasColumn('users', 'nickname'));
    }

    protected function extensions(): ExtensionManager
    {
        return $this->app()->getContainer()->make(ExtensionManager::class);
    }
}
