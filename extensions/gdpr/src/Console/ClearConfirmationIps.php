<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Console;

use Carbon\Carbon;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Gdpr\Models\Export;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class ClearConfirmationIps extends Command
{
    const RETENTION_DAYS = 90;

    protected $signature = 'gdpr:clear-confirmation-ips';
    protected $description = 'Clears IP addresses and other personal details from erasure requests and export downloads older than '.self::RETENTION_DAYS.' days.';

    public function handle(): void
    {
        $cutoff = Carbon::now()->subDays(static::RETENTION_DAYS);

        // Confirming sets both, so an IP without a date is from a request that was since cancelled.
        ErasureRequest::query()
            ->whereNotNull('confirmation_ip')
            ->where(fn (Builder $query) => $query
                ->whereNull('user_confirmed_at')
                ->orWhere('user_confirmed_at', '<=', $cutoff))
            ->update(['confirmation_ip' => null]);

        // Requests that still wait for a moderator keep their reason, however old. They
        // can't see those whose user is gone.
        ErasureRequest::query()
            ->whereNotNull('reason')
            ->where(fn (Builder $query) => $query
                ->where('processed_at', '<=', $cutoff)
                ->orWhere(fn (Builder $query) => $query
                    ->where('status', ErasureRequest::STATUS_CANCELLED)
                    ->where('cancelled_at', '<=', $cutoff))
                ->orWhere(fn (Builder $query) => $query
                    ->where('status', ErasureRequest::STATUS_AWAITING_USER_CONFIRMATION)
                    ->where('created_at', '<=', $cutoff))
                ->orWhere(fn (Builder $query) => $query
                    ->whereNull('user_id')
                    ->where('user_confirmed_at', '<=', $cutoff)))
            ->update(['reason' => null]);

        Export::query()
            ->where('downloaded_at', '<=', $cutoff)
            ->where(fn (Builder $query) => $query
                ->whereNotNull('downloaded_ip')
                ->orWhereNotNull('downloaded_user_agent'))
            ->update(['downloaded_ip' => null, 'downloaded_user_agent' => null]);
    }
}
