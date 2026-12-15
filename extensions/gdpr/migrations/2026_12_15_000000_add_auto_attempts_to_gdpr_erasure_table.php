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
    'up' => function (Builder $schema) {
        $schema->table('gdpr_erasure', function (Blueprint $table) use ($schema) {
            if (! $schema->hasColumn('gdpr_erasure', 'auto_attempts')) {
                $table->unsignedInteger('auto_attempts')->default(0);
            }

            if (! $schema->hasColumn('gdpr_erasure', 'processing_started_at')) {
                $table->dateTime('processing_started_at')->nullable();
            }

            if (! $schema->hasColumn('gdpr_erasure', 'previous_state')) {
                $table->text('previous_state')->nullable();
            }
        });
    },
    'down' => function (Builder $schema) {
        $schema->table('gdpr_erasure', function (Blueprint $table) use ($schema) {
            if ($schema->hasColumn('gdpr_erasure', 'previous_state')) {
                $table->dropColumn('previous_state');
            }

            if ($schema->hasColumn('gdpr_erasure', 'processing_started_at')) {
                $table->dropColumn('processing_started_at');
            }

            if ($schema->hasColumn('gdpr_erasure', 'auto_attempts')) {
                $table->dropColumn('auto_attempts');
            }
        });
    },
];
