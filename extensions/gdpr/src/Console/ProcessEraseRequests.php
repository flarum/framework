<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Console;

use Carbon\Carbon;
use Closure;
use Flarum\Gdpr\ErasureModes;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Illuminate\Console\Command;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class ProcessEraseRequests extends Command
{
    public const days = 30;
    public const MAX_ATTEMPTS = 3;
    public const MAX_STALE_REQUEUES = 3;
    public const STALE_PROCESSING_HOURS = ErasureRequest::STALE_PROCESSING_HOURS;
    protected $signature = 'gdpr:process-erase-requests';
    protected $description = 'Process erasure requests confirmed over 30 days ago, and retry those that got stuck.';

    public function handle(Queue $queue, ErasureModes $modes, LoggerInterface $logger): void
    {
        $this->requeueStaleRequests($queue, $logger);

        $cutoff = Carbon::now()->subDays(static::days);

        $this->due(ErasureRequest::query(), $cutoff)
            ->eachById(fn (ErasureRequest $request) => $this->continueOnFailure($request, $logger, function () use ($request, $queue, $modes, $cutoff): void {
                $request = $this->claim($request->id, $cutoff, $modes);

                if (! $request) {
                    return;
                }

                try {
                    $queue->push(new ErasureJob($request));
                } catch (Throwable $e) {
                    $request->releaseProcessing();

                    throw $e;
                }
            }));
    }

    /**
     * @param Builder<ErasureRequest> $query
     * @return Builder<ErasureRequest>
     */
    protected function due(Builder $query, Carbon $cutoff): Builder
    {
        return $query
            ->where('status', ErasureRequest::STATUS_USER_CONFIRMED)
            ->whereNotNull('user_confirmed_at')
            ->whereNull('processed_at')
            ->where('user_confirmed_at', '<=', $cutoff)
            ->whereNull('cancelled_at')
            ->where('auto_attempts', '<', static::MAX_ATTEMPTS);
    }

    /**
     * Reads the request again: it may have changed while earlier ones were erased.
     */
    protected function claim(int $id, Carbon $cutoff, ErasureModes $modes): ?ErasureRequest
    {
        return ErasureRequest::query()->getConnection()->transaction(function () use ($id, $cutoff, $modes) {
            $request = $this->due(ErasureRequest::query()->whereKey($id), $cutoff)->lockForUpdate()->first();

            $request?->forceFill($this->decision($request, $modes) + [
                'status' => ErasureRequest::STATUS_PROCESSING,
                'processing_started_at' => Carbon::now(),
                'auto_attempts' => $request->auto_attempts + 1,
                'requeue_attempts' => 0,
            ])->save();

            return $request;
        });
    }

    /**
     * @return array<string, mixed>
     */
    protected function decision(ErasureRequest $request, ErasureModes $modes): array
    {
        if ($request->mode_chosen && in_array($request->processed_mode, $modes->enabled(), true)) {
            return [];
        }

        $default = $modes->default();

        if ($default === null) {
            throw new RuntimeException('The default erasure mode is not enabled.');
        }

        return [
            'processed_by' => null,
            'processed_mode' => $default,
            'mode_chosen' => false,
            'processor_comment' => 'Automatically processed after '.static::days.' days through scheduled task.',
        ];
    }

    /**
     * One request that fails, or whose row is locked, must not stop the others.
     */
    protected function continueOnFailure(ErasureRequest $request, LoggerInterface $logger, Closure $process): void
    {
        try {
            $process();
        } catch (Throwable $e) {
            $message = sprintf('Failed to process erasure request #%d: %s', $request->id, $e->getMessage());
            $logger->error($message, ['exception' => $e, 'erasure_request_id' => $request->id]);

            if ($this->output !== null) {
                $this->error($message);
            }
        }
    }

    protected function requeueStaleRequests(Queue $queue, LoggerInterface $logger): void
    {
        $cutoff = Carbon::now()->subHours(static::STALE_PROCESSING_HOURS);

        // Re-queued rather than released, as the job may still be waiting on a
        // backlogged queue. The job's row lock makes duplicates safe.
        $this->stale(ErasureRequest::query(), $cutoff)
            ->eachById(fn (ErasureRequest $request) => $this->continueOnFailure($request, $logger, function () use ($request, $queue, $logger, $cutoff): void {
                $previous = [
                    'processing_started_at' => $request->getRawOriginal('processing_started_at'),
                    'requeue_attempts' => (int) $request->requeue_attempts,
                ];

                if ($previous['requeue_attempts'] >= static::MAX_STALE_REQUEUES) {
                    if ($request->releaseProcessing(static::MAX_ATTEMPTS, $cutoff)) {
                        $logger->error(
                            sprintf('Released stale erasure request #%d after %d re-queue attempts without completion.', $request->id, $previous['requeue_attempts']),
                            ['erasure_request_id' => $request->id, 'requeue_attempts' => $previous['requeue_attempts']]
                        );
                    }

                    return;
                }

                $reclaimed = $this->stale(ErasureRequest::query()->whereKey($request->id), $cutoff)
                    ->where('requeue_attempts', '<', static::MAX_STALE_REQUEUES)
                    ->update([
                        'processing_started_at' => Carbon::now(),
                        'requeue_attempts' => $previous['requeue_attempts'] + 1,
                    ]);

                if ($reclaimed === 0) {
                    return;
                }

                $request->refresh();

                try {
                    $queue->push(new ErasureJob($request));
                } catch (Throwable $e) {
                    // Matches nothing if the job did run, on the sync queue, and released the request.
                    ErasureRequest::query()
                        ->whereKey($request->id)
                        ->whereIn('status', [ErasureRequest::STATUS_PROCESSING, ErasureRequest::STATUS_MANUAL])
                        ->whereNull('processed_at')
                        ->update($previous);

                    throw $e;
                }

                $logger->warning(
                    sprintf('Re-queued stale %s erasure request #%d after %d hours without completion (attempt %d of %d).', $request->status, $request->id, static::STALE_PROCESSING_HOURS, $request->requeue_attempts, static::MAX_STALE_REQUEUES),
                    ['erasure_request_id' => $request->id, 'status' => $request->status, 'requeue_attempts' => $request->requeue_attempts]
                );
            }));
    }

    /**
     * @param Builder<ErasureRequest> $query
     * @return Builder<ErasureRequest>
     */
    protected function stale(Builder $query, Carbon $cutoff): Builder
    {
        return $query
            ->whereIn('status', [ErasureRequest::STATUS_PROCESSING, ErasureRequest::STATUS_MANUAL])
            ->whereNull('processed_at')
            ->whereNotNull('processing_started_at')
            ->where('processing_started_at', '<=', $cutoff);
    }
}
