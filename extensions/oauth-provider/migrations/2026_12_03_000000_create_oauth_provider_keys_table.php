<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('oauth_provider_keys', function (Blueprint $table): void {
    $table->string('id', 64)->primary();
    $table->string('type', 20);
    $table->text('key');
    // True for the key in use, null once replaced: unique indexes let NULLs
    // repeat on every supported database, so each type has one key in use.
    $table->boolean('in_use')->nullable();
    $table->dateTime('created_at');
    $table->dateTime('retired_at')->nullable();

    $table->unique(['type', 'in_use']);
});
