<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Database\SQLite;

use Closure;
use Illuminate\Database\SQLiteConnection as BaseConnection;
use PDO;

/**
 * Registers flarum_casefold() on every PDO it is given, reconnects, read and
 * direct connections included, so the grammar that calls it can never run without it.
 */
class SQLiteConnection extends BaseConnection
{
    public const CASEFOLD_FUNCTION = 'flarum_casefold';

    public function __construct($pdo, $database = '', $tablePrefix = '', array $config = [])
    {
        parent::__construct($this->withFunctions($pdo), $database, $tablePrefix, $config);
    }

    public function setPdo($pdo): static
    {
        return parent::setPdo($this->withFunctions($pdo));
    }

    public function setReadPdo($pdo): static
    {
        return parent::setReadPdo($this->withFunctions($pdo));
    }

    public function setDirectPdo($pdo): static
    {
        return parent::setDirectPdo($this->withFunctions($pdo));
    }

    /**
     * Simple case folding: SQLite's LOWER() and LIKE fold ASCII letters only,
     * and full folding (ß to ss) would change what a LIKE wildcard spans.
     */
    public static function registerFunctions(PDO $pdo): void
    {
        $casefold = static function (mixed $value): ?string {
            if ($value === null) {
                return null;
            }

            $value = (string) $value;

            return preg_match('/[\x80-\xFF]/', $value)
                ? mb_convert_case($value, MB_CASE_FOLD_SIMPLE, 'UTF-8')
                : strtolower($value);
        };

        // Illuminate opens a Pdo\Sqlite on PHP 8.4+; PHP 8.5 deprecates the PDO method.
        if ($pdo instanceof \Pdo\Sqlite) { // @phpstan-ignore class.notFound (PHP 8.3)
            $pdo->createFunction(self::CASEFOLD_FUNCTION, $casefold, 1, \Pdo\Sqlite::DETERMINISTIC); // @phpstan-ignore class.notFound, method.notFound (PHP 8.3)
        } else {
            $pdo->sqliteCreateFunction(self::CASEFOLD_FUNCTION, $casefold, 1, PDO::SQLITE_DETERMINISTIC);
        }
    }

    protected function getDefaultQueryGrammar(): SQLiteGrammar
    {
        return new SQLiteGrammar($this);
    }

    protected function withFunctions(PDO|Closure|null $pdo): PDO|Closure|null
    {
        if ($pdo instanceof Closure) {
            return static function () use ($pdo) {
                $resolved = $pdo();

                if ($resolved instanceof PDO) {
                    static::registerFunctions($resolved);
                }

                return $resolved;
            };
        }

        if ($pdo instanceof PDO) {
            static::registerFunctions($pdo);
        }

        return $pdo;
    }
}
