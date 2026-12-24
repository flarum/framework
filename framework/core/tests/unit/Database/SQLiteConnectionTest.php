<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Database;

use Flarum\Database\SQLite\SQLiteConnection;
use Flarum\Testing\unit\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\Test;

class SQLiteConnectionTest extends TestCase
{
    #[Test]
    public function the_casefold_function_exists_on_a_lazily_opened_connection(): void
    {
        $connection = new SQLiteConnection(fn (): PDO => $this->pdo());

        $this->assertSame('über', $this->fold($connection->getPdo()));
    }

    #[Test]
    public function the_casefold_function_exists_after_a_reconnect(): void
    {
        $connection = new SQLiteConnection($this->pdo());
        $connection->setPdo($this->pdo());

        $this->assertSame('über', $this->fold($connection->getPdo()));
    }

    #[Test]
    public function the_casefold_function_exists_on_the_read_connection(): void
    {
        $connection = new SQLiteConnection($this->pdo());
        $connection->setReadPdo(fn (): PDO => $this->pdo());

        $this->assertSame('über', $this->fold($connection->getReadPdo()));
    }

    #[Test]
    public function where_like_matches_every_letter_in_any_case(): void
    {
        $connection = new SQLiteConnection($this->pdo());

        $query = $connection->query()->fromSub(fn ($query) => $query->selectRaw("'Über uns' as title"), 'titles');

        $this->assertSame(1, (clone $query)->whereLike('title', '%ÜBER%')->count());
        $this->assertSame(1, (clone $query)->whereLike('title', '%über%')->count());
        $this->assertSame(0, (clone $query)->whereNotLike('title', '%über%')->count());
        $this->assertSame(0, (clone $query)->whereLike('title', '%über%', caseSensitive: true)->count());
    }

    #[Test]
    public function only_patterns_with_non_ascii_case_are_folded_in_php(): void
    {
        $connection = new SQLiteConnection($this->pdo());

        $sql = fn (string $pattern) => $connection->query()->from('posts')->whereLike('content', $pattern)->toSql();

        $this->assertStringNotContainsString(SQLiteConnection::CASEFOLD_FUNCTION, $sql('%lightsail%'));
        $this->assertStringNotContainsString(SQLiteConnection::CASEFOLD_FUNCTION, $sql('%支持中文%'));
        $this->assertStringContainsString(SQLiteConnection::CASEFOLD_FUNCTION, $sql('%über%'));
        $this->assertStringContainsString(SQLiteConnection::CASEFOLD_FUNCTION, $sql('%中文 Σ%'));
    }

    #[Test]
    public function the_casefold_function_exists_on_the_direct_connection(): void
    {
        $connection = new SQLiteConnection($this->pdo());
        $connection->setDirectPdo(fn (): PDO => $this->pdo());

        $this->assertSame('über', $this->fold($connection->getDirectPdo()));
    }

    #[Test]
    public function raw_sql_shows_every_binding(): void
    {
        $connection = new SQLiteConnection($this->pdo());

        $sql = $connection->query()->from('discussions')->whereLike('title', 'a%')->orWhereLike('title', 'ü%')->toRawSql();

        $this->assertStringContainsString("'a%'", $sql);
        $this->assertStringContainsString("'ü%'", $sql);
    }

    /**
     * As Illuminate opens it: a Pdo\Sqlite on PHP 8.4+.
     */
    private function pdo(): PDO
    {
        return method_exists(PDO::class, 'connect') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
    }

    private function fold(PDO $pdo): string
    {
        return $pdo->query("select flarum_casefold('ÜBER')")->fetchColumn();
    }
}
