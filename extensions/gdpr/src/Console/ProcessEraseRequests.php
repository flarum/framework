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
    public const MAX_STALE_REQUEUES = 3;
    public const STALE_PROCESSING_HOURS = 6;
    protected $signature = 'gdpr:process-erase-requests';
    protected $description = 'Process open erase requests with community default erase mode.';

    public function handle(Queue $queue, SettingsRepositoryInterface $settings, LoggerInterface $logger): void
    {
        $this->requeueStaleRequests($queue, $logger);

        $defaultMode = $settings->get('flarum-gdpr.default-erasure');
        $comment = 'Automatically processed after '.static::days.' days through scheduled task.';

        ErasureRequest::query()
            ->where('status', ErasureRequest::STATUS_USER_CONFIRMED)
            ->whereNotNull('user_confirmed_at')
            ->whereNull('processed_at')
            ->where('user_confirmed_at', '<=', Carbon::now()->subDays(static::days))
            ->whereNull('cancelled_at')
            ->where('auto_attempts', '<', static::MAX_ATTEMPTS)
            ->eachById(function (ErasureRequest $request) use ($queue, $logger, $defaultMode, $comment) {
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
                        'processing_started_at' => Carbon::now(),
                        'auto_attempts' => $request->auto_attempts + 1,
                        'requeue_attempts' => 0,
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

    protected function requeueStaleRequests(Queue $queue, LoggerInterface $logger): void
    {
        $cutoff = Carbon::now()->subHours(static::STALE_PROCESSING_HOURS);

        // Re-queue rather than resetting to user_confirmed so a backlogged worker
        // does not lose a moderator's chosen mode, an admin deletion, or consume
        // automatic retry attempts; ErasureJob's row lock makes duplicates safe.
        // Cap re-queues so a permanently timing-out job does not loop forever.
        ErasureRequest::query()
            ->whereIn('status', [ErasureRequest::STATUS_PROCESSING, ErasureRequest::STATUS_MANUAL])
            ->whereNull('processed_at')
            ->whereNotNull('processing_started_at')
            ->where('processing_started_at', '<=', $cutoff)
            ->eachById(function (ErasureRequest $request) use ($queue, $logger, $cutoff) {
                $previousStartedAt = $request->getRawOriginal('processing_started_at');
                $previousRequeues = (int) $request->requeue_attempts;

                if ($previousRequeues >= static::MAX_STALE_REQUEUES) {
                    if ($request->status === ErasureRequest::STATUS_PROCESSING) {
                        ErasureRequest::query()
                            ->whereKey($request->id)
                            ->where('status', ErasureRequest::STATUS_PROCESSING)
                            ->whereNull('processed_at')
                            ->update([
                                'auto_attempts' => max((int) $request->auto_attempts, static::MAX_ATTEMPTS),
                            ]);
                    }

                    if ($request->releaseProcessing()) {
                        $logger->error(
                            sprintf('Released stale erasure request #%d after %d re-queue attempts without completion.', $request->id, $previousRequeues),
                            ['erasure_request_id' => $request->id, 'requeue_attempts' => $previousRequeues]
                        );
                    }

                    return;
                }

                $reclaimed = ErasureRequest::query()
                    ->whereKey($request->id)
                    ->whereIn('status', [ErasureRequest::STATUS_PROCESSING, ErasureRequest::STATUS_MANUAL])
                    ->whereNull('processed_at')
                    ->whereNotNull('processing_started_at')
                    ->where('processing_started_at', '<=', $cutoff)
                    ->where('requeue_attempts', '<', static::MAX_STALE_REQUEUES)
                    ->update([
                        'processing_started_at' => Carbon::now(),
                        'requeue_attempts' => $previousRequeues + 1,
                    ]);

                if ($reclaimed === 0) {
                    return;
                }

                $request->refresh();

                try {
                    $queue->push(new ErasureJob($request));

                    $logger->warning(
                        sprintf('Re-queued stale %s erasure request #%d after %d hours without completion (attempt %d of %d).', $request->status, $request->id, static::STALE_PROCESSING_HOURS, $request->requeue_attempts, static::MAX_STALE_REQUEUES),
                        ['erasure_request_id' => $request->id, 'status' => $request->status, 'requeue_attempts' => $request->requeue_attempts]
                    );
                } catch (Throwable $e) {
                    // Leave the request in its prior state for the next scheduled run
                    // rather than releasing it and dropping the chosen mode.
                    ErasureRequest::query()
                        ->whereKey($request->id)
                        ->whereIn('status', [ErasureRequest::STATUS_PROCESSING, ErasureRequest::STATUS_MANUAL])
                        ->whereNull('processed_at')
                        ->update([
                            'processing_started_at' => $previousStartedAt,
                            'requeue_attempts' => $previousRequeues,
                        ]);

                    $message = sprintf('Failed to re-queue stale erasure request #%d: %s', $request->id, $e->getMessage());
                    $logger->error($message, ['exception' => $e, 'erasure_request_id' => $request->id]);

                    if ($this->output !== null) {
                        $this->error($message);
                    }
                }
            });
    }
}
