<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Console;

use Carbon\Carbon;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Console\Command;
use Illuminate\Contracts\Queue\Queue;
use Psr\Log\LoggerInterface;
use Throwable;

class ProcessEraseRequests extends Command
{
    public const days = 30;
    public const MAX_ATTEMPTS = 3;
    protected $signature = 'gdpr:process-erase-requests';
    protected $description = 'Process open erase requests with community default erase mode.';

    public function handle(Queue $queue, SettingsRepositoryInterface $settings, LoggerInterface $logger): void
    {
        $defaultMode = $settings->get('flarum-gdpr.default-erasure');
        $comment = 'Automatically processed after '.static::days.' days through scheduled task.';

        ErasureRequest::query()
            ->where('status', ErasureRequest::STATUS_USER_CONFIRMED)
            ->whereNotNull('user_confirmed_at')
            ->whereNull('processed_at')
            ->where('user_confirmed_at', '<=', Carbon::now()->subDays(static::days))
            ->whereNull('cancelled_at')
            ->where('auto_attempts', '<', static::MAX_ATTEMPTS)
            ->each(function (ErasureRequest $request) use ($queue, $logger, $defaultMode, $comment) {
                $claimed = ErasureRequest::query()
                    ->whereKey($request->id)
                    ->where('status', ErasureRequest::STATUS_USER_CONFIRMED)
                    ->whereNull('processed_at')
                    ->whereNull('cancelled_at')
                    ->where('auto_attempts', '<', static::MAX_ATTEMPTS)
                    ->update([
                        'status' => ErasureRequest::STATUS_PROCESSING,
                        'processed_by' => null,
                        'processed_mode' => $defaultMode,
                        'processor_comment' => $comment,
                        'auto_attempts' => $request->auto_attempts + 1,
                    ]);

                if ($claimed === 0) {
                    return;
                }

                $request->refresh();

                try {
                    $queue->push(new ErasureJob($request));
                } catch (Throwable $e) {
                    $request->releaseProcessing();

                    $message = sprintf('Failed to process scheduled erasure request #%d: %s', $request->id, $e->getMessage());
                    $logger->error($message, ['exception' => $e, 'erasure_request_id' => $request->id]);

                    if ($this->output !== null) {
                        $this->error($message);
                    }
                }
            });
    }
}
