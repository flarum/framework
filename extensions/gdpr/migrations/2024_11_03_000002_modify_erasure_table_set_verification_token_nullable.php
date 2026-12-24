<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema): void {
        $schema->table('gdpr_erasure', function (Blueprint $table): void {
            $table->string('verification_token')->nullable()->change();
        });
    },
    'down' => function (Builder $schema): void {
        $schema->table('gdpr_erasure', function (Blueprint $table): void {
            $table->string('verification_token')->nullable(false)->change();
        });
    },
];
