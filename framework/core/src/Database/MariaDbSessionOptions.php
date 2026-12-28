<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Database;

use PDO;

/**
 * MariaDB 11.6.2+ enables innodb_snapshot_isolation by default. Under REPEATABLE
 * READ, a plain read in a transaction can make later foreign-key inserts fail
 * with error 1020 when another transaction has updated the parent row.
 */
class MariaDbSessionOptions
{
    /**
     * The MariaDB version comment limits this to 11.6.2 and later; older
     * releases ignore the innodb_snapshot_isolation clause.
     */
    public const INIT_COMMAND = 'SET SESSION innodb_lock_wait_timeout = @@innodb_lock_wait_timeout /*M!110602 , innodb_snapshot_isolation = OFF */';

    public const PDO_INIT_KEY = 'init_command';

    /**
     * Merge snapshot-isolation session options into a database connection config.
     *
     * @param array<string, mixed> $config
     */
    public static function apply(array &$config): void
    {
        if (($config['driver'] ?? '') !== 'mariadb') {
            return;
        }

        $options = $config['options'] ?? [];

        if (self::usesPdoInitCommand($options)) {
            self::appendInitCommand($options);
        } else {
            $options = self::mergeOptionsArray($options);
        }

        $config['options'] = $options;
    }

    /**
     * @param array<int|string, mixed> $options
     */
    protected static function usesPdoInitCommand(array $options): bool
    {
        return array_key_exists(PDO::MYSQL_ATTR_INIT_COMMAND, $options)
            || array_key_exists(self::PDO_INIT_KEY, $options);
    }

    /**
     * @param array<int|string, mixed> $options
     */
    protected static function appendInitCommand(array &$options): void
    {
        $key = array_key_exists(PDO::MYSQL_ATTR_INIT_COMMAND, $options)
            ? PDO::MYSQL_ATTR_INIT_COMMAND
            : self::PDO_INIT_KEY;

        $existing = (string) ($options[$key] ?? '');

        if ($existing !== '' && str_contains($existing, 'innodb_snapshot_isolation')) {
            return;
        }

        $options[$key] = $existing === ''
            ? self::INIT_COMMAND
            : rtrim($existing, ';').'; '.self::INIT_COMMAND;
    }

    /**
     * @param array<int|string, mixed> $options
     *
     * @return array<int|string, mixed>
     */
    protected static function mergeOptionsArray(array $options): array
    {
        if (! isset($options['options']) || ! is_array($options['options'])) {
            $options['options'] = [];
        }

        $nested = $options['options'];

        if (($nested['init_command'] ?? '') !== '' && str_contains((string) $nested['init_command'], 'innodb_snapshot_isolation')) {
            return $options;
        }

        $nested['init_command'] = ($nested['init_command'] ?? '') === ''
            ? self::INIT_COMMAND
            : rtrim((string) $nested['init_command'], ';').'; '.self::INIT_COMMAND;

        $options['options'] = $nested;

        return $options;
    }
}