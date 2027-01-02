<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

$columns = [
    'access_tokens' => ['token', 40],
    'api_keys' => ['key', 100],
    'email_tokens' => ['token', 100],
    'password_tokens' => ['token', 100],
    'registration_tokens' => ['token', 100],
    'unsubscribe_tokens' => ['token', 100],
];

$setCollation = function (Builder $schema, string $collation) use ($columns) {
    foreach ($columns as $table => [$column, $length]) {
        $schema->table($table, function (Blueprint $table) use ($column, $length, $collation) {
            $table->string($column, $length)->collation($collation)->change();
        });
    }
};

// SQLite's default collation is already binary.
return [
    'up' => function (Builder $schema) use ($setCollation) {
        match ($schema->getConnection()->getDriverName()) {
            'pgsql' => $setCollation($schema, 'C'),
            'mysql', 'mariadb' => $setCollation($schema, 'utf8mb4_bin'),
            default => null,
        };
    },

    'down' => function (Builder $schema) use ($setCollation) {
        match ($schema->getConnection()->getDriverName()) {
            'pgsql' => $setCollation($schema, 'default'),
            'mysql', 'mariadb' => $setCollation($schema, 'utf8mb4_unicode_ci'),
            default => null,
        };
    },
];
