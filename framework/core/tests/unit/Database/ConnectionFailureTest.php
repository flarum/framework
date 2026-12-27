<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Database;

use Exception;
use Flarum\Database\ConnectionFailure;
use Flarum\Testing\unit\TestCase;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class ConnectionFailureTest extends TestCase
{
    /**
     * Messages and error info as PDO reports them when connecting
     * (MariaDB 11.8 and PostgreSQL 18, except where noted).
     */
    public static function temporaryFailures(): array
    {
        return [
            'max_user_connections (MariaDB/MySQL 1226)' => ['HY000', 1226, "SQLSTATE[HY000] [1226] User 'flarum' has exceeded the 'max_user_connections' resource (current value: 1)"],
            'too many connections (MariaDB 1040)' => ['HY000', 1040, 'SQLSTATE[HY000] [1040] Too many connections'],
            'too many connections (MySQL 1040)' => ['08004', 1040, 'SQLSTATE[08004] [1040] Too many connections'],
            'too many concurrent connections for the user (MySQL 1203)' => ['42000', 1203, "SQLSTATE[42000] [1203] User flarum already has more than 'max_user_connections' active connections"],
            'connection refused (MySQL)' => ['HY000', 2002, 'SQLSTATE[HY000] [2002] Connection refused'],
            'socket backlog full (MySQL)' => ['HY000', 2002, 'SQLSTATE[HY000] [2002] Resource temporarily unavailable'],
            'connection timed out (MySQL)' => ['HY000', 2002, 'SQLSTATE[HY000] [2002] Connection timed out'],
            'cannot reach server (MySQL 2003)' => ['HY000', 2003, "SQLSTATE[HY000] [2003] Can't connect to MySQL server on '10.0.0.5' (111)"],
            'server has gone away (MySQL 2006)' => ['HY000', 2006, 'SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'],
            'lost connection (MySQL 2013)' => ['HY000', 2013, 'SQLSTATE[HY000]: General error: 2013 Lost connection to server during query'],
            'connection refused (PostgreSQL)' => ['08006', 7, "SQLSTATE[08006] [7] connection to server at \"127.0.0.1\", port 5999 failed: Connection refused\n\tIs the server running on that host and accepting TCP/IP connections?"],
            'role connection limit (PostgreSQL)' => ['08006', 7, 'SQLSTATE[08006] [7] connection to server at "127.0.0.1", port 5433 failed: FATAL:  too many connections for role "limited"'],
            'max_connections (PostgreSQL)' => ['08006', 7, 'SQLSTATE[08006] [7] connection to server at "127.0.0.1", port 5433 failed: FATAL:  sorry, too many clients already'],
            'not yet accepting connections (PostgreSQL)' => ['08006', 7, 'SQLSTATE[08006] [7] connection to server at "127.0.0.1", port 5433 failed: FATAL:  the database system is not yet accepting connections'],
            'starting up (PostgreSQL)' => ['08006', 7, 'SQLSTATE[08006] [7] connection to server at "127.0.0.1", port 5433 failed: FATAL:  the database system is starting up'],
        ];
    }

    public static function permanentFailures(): array
    {
        return [
            'wrong password (MariaDB)' => ['HY000', 1045, "SQLSTATE[HY000] [1045] Access denied for user 'flarum'@'127.0.0.1' (using password: YES)"],
            'wrong password (PostgreSQL)' => ['08006', 7, 'SQLSTATE[08006] [7] connection to server at "127.0.0.1", port 5433 failed: FATAL:  password authentication failed for user "flarum"'],
            'unknown database (MariaDB)' => ['HY000', 1049, "SQLSTATE[HY000] [1049] Unknown database 'nope'"],
            'unknown database (PostgreSQL)' => ['08006', 7, 'SQLSTATE[08006] [7] connection to server at "127.0.0.1", port 5433 failed: FATAL:  database "nope" does not exist'],
            'unknown host (MySQL 2002)' => ['HY000', 2002, 'SQLSTATE[HY000] [2002] php_network_getaddresses: getaddrinfo for dbhost failed: Name or service not known'],
            'missing socket (MySQL 2002)' => ['HY000', 2002, 'SQLSTATE[HY000] [2002] No such file or directory'],
            'missing socket (PostgreSQL before 14)' => ['08006', 7, "SQLSTATE[08006] [7] could not connect to server: No such file or directory\n\tIs the server running locally and accepting\n\tconnections on Unix domain socket \"/tmp/.s.PGSQL.5432\"?"],
            'IPv6 refused, then wrong password over IPv4 (PostgreSQL)' => ['08006', 7, "SQLSTATE[08006] [7] connection to server at \"localhost\" (::1), port 5432 failed: Connection refused\n\tIs the server running on that host and accepting TCP/IP connections?\nconnection to server at \"localhost\" (127.0.0.1), port 5432 failed: FATAL:  password authentication failed for user \"flarum\""],
            'missing table' => ['42S02', 1146, "SQLSTATE[42S02]: Base table or view not found: 1146 Table 'flarum_test.settings' doesn't exist"],
        ];
    }

    #[Test]
    #[DataProvider('temporaryFailures')]
    public function a_connection_the_server_refuses_for_now_is_temporary(string $sqlState, int $code, string $message)
    {
        $this->assertTrue(ConnectionFailure::isTemporary($this->queryException($sqlState, $code, $message)));
    }

    #[Test]
    #[DataProvider('permanentFailures')]
    public function a_misconfiguration_or_query_error_is_not_temporary(string $sqlState, int $code, string $message)
    {
        $this->assertFalse(ConnectionFailure::isTemporary($this->queryException($sqlState, $code, $message)));
    }

    #[Test]
    public function it_looks_through_wrapping_exceptions()
    {
        $wrapped = new RuntimeException('Booting failed', 0, $this->queryException('HY000', 1226, "SQLSTATE[HY000] [1226] User 'flarum' has exceeded the 'max_user_connections' resource (current value: 1)"));

        $this->assertTrue(ConnectionFailure::isTemporary($wrapped));
    }

    #[Test]
    public function an_error_unrelated_to_the_database_is_not_temporary()
    {
        $this->assertFalse(ConnectionFailure::isTemporary(new Exception('Too many connections')));
    }

    /**
     * Wrap the connector's PDOException the way Illuminate's Connection does.
     */
    private function queryException(string $sqlState, int $code, string $message): QueryException
    {
        $pdo = new PDOException($message, $code);
        $pdo->errorInfo = [$sqlState, $code, preg_replace('/^SQLSTATE\[\w+\] \[\d+\] /', '', $message)];

        return new QueryException('flarum', 'select `value`, `key` from `settings`', [], $pdo);
    }
}
