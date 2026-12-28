<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Tests\integration;

use Flarum\Extension\ExtensionManager;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * ExtensionManager::migrateDown() is what the admin panel's Purge button runs.
 */
class PurgeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-mentions');

        $this->app();
    }

    protected function tearDown(): void
    {
        // The rest of the suite needs the extension's schema back.
        $this->extensions()->migrate($this->extensions()->getExtension('flarum-mentions'));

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
        $this->assertTrue($this->database()->getSchemaBuilder()->hasTable('post_mentions_post'));

        $this->extensions()->migrateDown($this->extensions()->getExtension('flarum-mentions'));

        $schema = $this->database()->getSchemaBuilder();

        foreach (['post_mentions_post', 'post_mentions_user', 'post_mentions_group', 'mentions_posts', 'mentions_users'] as $table) {
            $this->assertFalse($schema->hasTable($table), "$table is dropped");
        }

        $this->assertSame(0, $this->database()->table('migrations')->where('extension', 'flarum-mentions')->count());
    }

    protected function extensions(): ExtensionManager
    {
        return $this->app()->getContainer()->make(ExtensionManager::class);
    }
}
