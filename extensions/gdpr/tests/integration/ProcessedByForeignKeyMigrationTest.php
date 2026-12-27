<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Tests\integration;

use Carbon\Carbon;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Testing\integration\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use PHPUnit\Framework\Attributes\Test;

class ProcessedByForeignKeyMigrationTest extends TestCase
{
    private const string MIGRATION = __DIR__.'/../../migrations/2026_12_15_000001_null_processed_by_on_user_delete_in_gdpr_erasure_table.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr');
    }

    private function schema(): Builder
    {
        return $this->database()->getSchemaBuilder();
    }

    private function runMigration(string $direction): void
    {
        (require self::MIGRATION)[$direction]($this->schema());
    }

    /**
     * @return array<string, string> The "on delete" action of each foreign key, by column.
     */
    private function onDeleteActions(): array
    {
        $actions = [];

        foreach ($this->schema()->getForeignKeys('gdpr_erasure') as $key) {
            $actions[$key['columns'][0]] = $key['on_delete'];
        }

        return $actions;
    }

    #[Test]
    public function deleting_the_processor_clears_processed_by(): void
    {
        $this->app();

        $this->assertSame('set null', $this->onDeleteActions()['processed_by']);
    }

    #[Test]
    public function only_processors_who_no_longer_exist_are_cleared(): void
    {
        $this->app();

        try {
            // Also the state an upgrade interrupted halfway leaves behind.
            $this->schema()->table('gdpr_erasure', function (Blueprint $table): void {
                $table->dropForeign(['processed_by']);
            });

            foreach ([101 => 1, 102 => 9999, 103 => null] as $id => $processedBy) {
                $this->database()->table('gdpr_erasure')->insert([
                    'id' => $id,
                    'status' => ErasureRequest::STATUS_PROCESSED,
                    'created_at' => Carbon::now(),
                    'processed_by' => $processedBy,
                ]);
            }

            $this->runMigration('up');

            $this->assertEquals(
                [101 => 1, 102 => null, 103 => null],
                $this->database()->table('gdpr_erasure')->whereIn('id', [101, 102, 103])->pluck('processed_by', 'id')->all()
            );
            $this->assertEquals(['processed_by' => 'set null', 'user_id' => 'set null'], $this->onDeleteActions());
        } finally {
            // Changing the schema commits the test's transaction on MySQL and MariaDB.
            $this->database()->table('gdpr_erasure')->whereIn('id', [101, 102, 103])->delete();
        }
    }
}
