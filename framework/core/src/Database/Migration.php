<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Database;

use Flarum\Extend\Settings;
use Flarum\Settings\DatabaseSettingsRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * Migration factory.
 *
 * Implements some handy shortcuts for creating typical migrations.
 */
abstract class Migration
{
    public static function createTable(string $name, callable $definition, callable|bool|null $shouldRun = null, array $dependsOn = []): array
    {
        return [
            ...($shouldRun === null ? [] : ['shouldRun' => $shouldRun]),
            ...($dependsOn === [] ? [] : ['dependsOn' => $dependsOn]),
            'up' => function (Builder $schema) use ($name, $definition): void {
                $schema->create($name, function (Blueprint $table) use ($definition, $schema): void {
                    $definition($table, $schema);
                });
            },
            'down' => function (Builder $schema) use ($name): void {
                $schema->drop($name);
            }
        ];
    }

    public static function createTableIfNotExists(string $name, callable $definition, callable|bool|null $shouldRun = null, array $dependsOn = []): array
    {
        return [
            ...($shouldRun === null ? [] : ['shouldRun' => $shouldRun]),
            ...($dependsOn === [] ? [] : ['dependsOn' => $dependsOn]),
            'up' => function (Builder $schema) use ($name, $definition): void {
                if (! $schema->hasTable($name)) {
                    $schema->create($name, function (Blueprint $table) use ($definition, $schema): void {
                        $definition($table, $schema);
                    });
                }
            },
            'down' => function (Builder $schema) use ($name): void {
                $schema->dropIfExists($name);
            }
        ];
    }

    public static function renameTable(string $from, string $to, callable|bool|null $shouldRun = null, array $dependsOn = []): array
    {
        return [
            ...($shouldRun === null ? [] : ['shouldRun' => $shouldRun]),
            ...($dependsOn === [] ? [] : ['dependsOn' => $dependsOn]),
            'up' => function (Builder $schema) use ($from, $to): void {
                $schema->rename($from, $to);
            },
            'down' => function (Builder $schema) use ($from, $to): void {
                $schema->rename($to, $from);
            }
        ];
    }

    public static function addColumns(string $tableName, array $columnDefinitions, callable|bool|null $shouldRun = null, array $dependsOn = []): array
    {
        return [
            ...($shouldRun === null ? [] : ['shouldRun' => $shouldRun]),
            ...($dependsOn === [] ? [] : ['dependsOn' => $dependsOn]),
            'up' => function (Builder $schema) use ($tableName, $columnDefinitions): void {
                $schema->table($tableName, function (Blueprint $table) use ($columnDefinitions): void {
                    foreach ($columnDefinitions as $columnName => $options) {
                        $type = array_shift($options);
                        $table->addColumn($type, $columnName, $options);
                    }
                });
            },
            'down' => function (Builder $schema) use ($tableName, $columnDefinitions): void {
                $schema->table($tableName, function (Blueprint $table) use ($columnDefinitions): void {
                    $table->dropColumn(array_keys($columnDefinitions));
                });
            }
        ];
    }

    public static function dropColumns(string $tableName, array $columnDefinitions, callable|bool|null $shouldRun = null, array $dependsOn = []): array
    {
        $inverse = static::addColumns($tableName, $columnDefinitions);

        return [
            ...($shouldRun === null ? [] : ['shouldRun' => $shouldRun]),
            ...($dependsOn === [] ? [] : ['dependsOn' => $dependsOn]),
            'up' => $inverse['down'],
            'down' => $inverse['up']
        ];
    }

    public static function renameColumn(string $tableName, string $from, string $to, callable|bool|null $shouldRun = null, array $dependsOn = []): array
    {
        return static::renameColumns($tableName, [$from => $to], $shouldRun, $dependsOn);
    }

    public static function renameColumns(string $tableName, array $columnNames, callable|bool|null $shouldRun = null, array $dependsOn = []): array
    {
        return [
            ...($shouldRun === null ? [] : ['shouldRun' => $shouldRun]),
            ...($dependsOn === [] ? [] : ['dependsOn' => $dependsOn]),
            'up' => function (Builder $schema) use ($tableName, $columnNames): void {
                foreach ($columnNames as $from => $to) {
                    $schema->table($tableName, function (Blueprint $table) use ($from, $to): void {
                        $table->renameColumn($from, $to);
                    });
                }
            },
            'down' => function (Builder $schema) use ($tableName, $columnNames): void {
                foreach ($columnNames as $to => $from) {
                    $schema->table($tableName, function (Blueprint $table) use ($from, $to): void {
                        $table->renameColumn($from, $to);
                    });
                }
            }
        ];
    }

    /**
     * Add default values for config values.
     *
     * You generally should use the Settings extender's `default` method instead to register settings.
     * @see Settings::default()
     */
    public static function addSettings(array $defaults, callable|bool|null $shouldRun = null, array $dependsOn = []): array
    {
        return [
            ...($shouldRun === null ? [] : ['shouldRun' => $shouldRun]),
            ...($dependsOn === [] ? [] : ['dependsOn' => $dependsOn]),
            'up' => function (Builder $schema) use ($defaults): void {
                $settings = new DatabaseSettingsRepository(
                    $schema->getConnection()
                );

                foreach ($defaults as $key => $value) {
                    $settings->set($key, $value);
                }
            },
            'down' => function (Builder $schema) use ($defaults): void {
                $settings = new DatabaseSettingsRepository(
                    $schema->getConnection()
                );

                foreach (array_keys($defaults) as $key) {
                    $settings->delete($key);
                }
            }
        ];
    }

    public static function addPermissions(array $permissions, callable|bool|null $shouldRun = null, array $dependsOn = []): array
    {
        $rows = [];

        foreach ($permissions as $permission => $groups) {
            foreach ((array) $groups as $group) {
                $rows[] = [
                    'group_id' => $group,
                    'permission' => $permission,
                ];
            }
        }

        return [
            ...($shouldRun === null ? [] : ['shouldRun' => $shouldRun]),
            ...($dependsOn === [] ? [] : ['dependsOn' => $dependsOn]),
            'up' => function (Builder $schema) use ($rows): void {
                $db = $schema->getConnection();

                foreach ($rows as $row) {
                    if ($db->table('group_permission')->where($row)->exists()) {
                        continue;
                    }

                    if ($db->table('groups')->where('id', $row['group_id'])->doesntExist()) {
                        continue;
                    }

                    $db->table('group_permission')->insert($row);
                }
            },

            'down' => function (Builder $schema) use ($rows): void {
                $db = $schema->getConnection();

                foreach ($rows as $row) {
                    $db->table('group_permission')->where($row)->delete();
                }
            }
        ];
    }
}
