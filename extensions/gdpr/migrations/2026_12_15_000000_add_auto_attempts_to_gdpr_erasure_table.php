<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Gdpr\Models\ErasureRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => function (Builder $schema): void {
        $schema->table('gdpr_erasure', function (Blueprint $table) use ($schema): void {
            if (! $schema->hasColumn('gdpr_erasure', 'auto_attempts')) {
                $table->unsignedInteger('auto_attempts')->default(0);
            }

            if (! $schema->hasColumn('gdpr_erasure', 'requeue_attempts')) {
                $table->unsignedInteger('requeue_attempts')->default(0);
            }

            if (! $schema->hasColumn('gdpr_erasure', 'processing_started_at')) {
                $table->dateTime('processing_started_at')->nullable();
            }

            if (! $schema->hasColumn('gdpr_erasure', 'previous_state')) {
                $table->longText('previous_state')->nullable();
            }
        });

        // Requests re-submitted after a failed erasure on earlier versions could
        // still carry a stale processed_at timestamp while open.
        $schema->getConnection()
            ->table('gdpr_erasure')
            ->whereIn('status', [
                ErasureRequest::STATUS_AWAITING_USER_CONFIRMATION,
                ErasureRequest::STATUS_USER_CONFIRMED,
            ])
            ->whereNotNull('processed_at')
            ->update(['processed_at' => null]);
    },
    'down' => function (Builder $schema): void {
        $schema->table('gdpr_erasure', function (Blueprint $table) use ($schema): void {
            if ($schema->hasColumn('gdpr_erasure', 'previous_state')) {
                $table->dropColumn('previous_state');
            }

            if ($schema->hasColumn('gdpr_erasure', 'processing_started_at')) {
                $table->dropColumn('processing_started_at');
            }

            if ($schema->hasColumn('gdpr_erasure', 'requeue_attempts')) {
                $table->dropColumn('requeue_attempts');
            }

            if ($schema->hasColumn('gdpr_erasure', 'auto_attempts')) {
                $table->dropColumn('auto_attempts');
            }
        });
    },
];
