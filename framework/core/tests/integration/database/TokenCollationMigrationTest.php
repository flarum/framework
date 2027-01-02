<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\database;

use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class TokenCollationMigrationTest extends TestCase
{
    private const COLUMNS = [
        'access_tokens' => ['token', 40],
        'api_keys' => ['key', 100],
        'email_tokens' => ['token', 100],
        'password_tokens' => ['token', 100],
        'registration_tokens' => ['token', 100],
        'unsubscribe_tokens' => ['token', 100],
    ];

    private function assertColumns(?string $collation): void
    {
        foreach (self::COLUMNS as $table => [$name, $length]) {
            $column = collect($this->database()->getSchemaBuilder()->getColumns($table))->firstWhere('name', $name);

            // PostgreSQL before 15 reports the default collation as an empty string.
            $this->assertSame($collation, $column['collation'] ?: null, $table);
            $this->assertFalse($column['nullable'], $table);

            if ($this->database()->getDriverName() !== 'sqlite') {
                $this->assertStringContainsString("($length)", $column['type'], $table);
            }
        }
    }

    private function binaryCollation(): ?string
    {
        return match ($this->database()->getDriverName()) {
            'pgsql' => 'C',
            'mysql', 'mariadb' => 'utf8mb4_bin',
            // SQLite reports no collation for a column that uses its default, which is binary.
            'sqlite' => null,
        };
    }

    private function runMigration(string $direction): void
    {
        $migration = require __DIR__.'/../../../migrations/2027_01_02_000000_use_binary_collation_for_token_columns.php';

        $migration[$direction]($this->database()->getSchemaBuilder());
    }

    #[Test]
    public function token_columns_use_a_binary_collation(): void
    {
        $this->app();

        $this->assertColumns($this->binaryCollation());
    }

    #[Test]
    public function rolling_back_restores_the_default_collation(): void
    {
        $this->app();

        try {
            $this->runMigration('down');

            $this->assertColumns(match ($this->database()->getDriverName()) {
                'mysql', 'mariadb' => 'utf8mb4_unicode_ci',
                'pgsql', 'sqlite' => null,
            });
        } finally {
            $this->runMigration('up');
        }

        $this->assertColumns($this->binaryCollation());
    }
}
