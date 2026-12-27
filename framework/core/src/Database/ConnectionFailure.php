<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Database;

use Illuminate\Support\Str;
use PDOException;
use Throwable;

/**
 * Not Illuminate's lost-connection detector: it also matches wrong credentials (MySQL 1045).
 *
 * @internal
 */
class ConnectionFailure
{
    private const array TEMPORARY_MYSQL_ERRORS = [
        1040, // Too many connections
        1203, // User already has more than 'max_user_connections' active connections
        1226, // User has exceeded the 'max_user_connections' resource
        2003, // Can't connect to server
        2006, // Server has gone away
        2013, // Lost connection during query
    ];

    /**
     * MySQL's 2002 also covers a misspelt host or a missing socket file.
     */
    private const array TEMPORARY_MYSQL_2002_MESSAGES = [
        'Connection refused',
        'Connection timed out',
        'Resource temporarily unavailable',
        'Temporary failure in name resolution',
    ];

    /**
     * PostgreSQL reports every connection failure as SQLSTATE 08006, wrong
     * credentials included, so only these (English) messages mark one as temporary.
     */
    private const array TEMPORARY_POSTGRES_MESSAGES = [
        'Connection refused',
        'too many connections for',
        'sorry, too many clients already',
        'remaining connection slots are reserved',
        'the database system is starting up',
        'the database system is not yet accepting connections',
        'the database system is shutting down',
        'the database system is in recovery mode',
    ];

    /**
     * libpq reports a failure for each address it tried, so one may have been refused
     * while another reached a server that rejected the credentials or database.
     */
    private const array PERMANENT_POSTGRES_MESSAGES = [
        'authentication failed',
        'does not exist',
        'pg_hba.conf',
    ];

    /**
     * Whether the error, or one it wraps, is the database refusing or dropping
     * the connection in a way that should pass, rather than a misconfiguration.
     */
    public static function isTemporary(Throwable $e): bool
    {
        for (; $e; $e = $e->getPrevious()) {
            if ($e instanceof PDOException && self::causedByTemporaryFailure($e)) {
                return true;
            }
        }

        return false;
    }

    private static function causedByTemporaryFailure(PDOException $e): bool
    {
        $message = $e->getMessage();

        if (($e->errorInfo[0] ?? null) === '08006') {
            return Str::contains($message, self::TEMPORARY_POSTGRES_MESSAGES)
                && ! Str::contains($message, self::PERMANENT_POSTGRES_MESSAGES);
        }

        return match ($e->errorInfo[1] ?? null) {
            2002 => Str::contains($message, self::TEMPORARY_MYSQL_2002_MESSAGES),
            default => in_array($e->errorInfo[1] ?? null, self::TEMPORARY_MYSQL_ERRORS, true),
        };
    }
}
