<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Models;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\Database\ScopeVisibilityTrait;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Psr\Log\LoggerInterface;

/**
 * @property int         $id
 * @property int         $user_id
 * @property User        $user
 * @property string|null $verification_token
 * @property string      $status
 * @property string|null $reason
 * @property Carbon      $created_at
 * @property Carbon|null $user_confirmed_at
 * @property int|null    $processed_by
 * @property User|null   $processedBy
 * @property string|null $processor_comment
 * @property Carbon|null $processed_at
 * @property string|null $processed_mode
 * @property bool        $mode_chosen Whether a moderator chose processed_mode.
 * @property Carbon|null $cancelled_at
 * @property string|null $confirmation_ip
 * @property int         $auto_attempts
 * @property int         $requeue_attempts
 * @property Carbon|null $processing_started_at
 * @property array|null  $previous_state
 */
class ErasureRequest extends AbstractModel
{
    use ScopeVisibilityTrait;

    public const STATUS_AWAITING_USER_CONFIRMATION = 'awaiting_user_confirmation';
    public const STATUS_USER_CONFIRMED = 'user_confirmed';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_MANUAL = 'manual';

    public const STALE_PROCESSING_HOURS = 6;

    public const MODE_ANONYMIZATION = 'anonymization';
    public const MODE_DELETION = 'deletion';

    protected $table = 'gdpr_erasure';

    protected $casts = [
        'created_at' => 'datetime',
        'user_confirmed_at' => 'datetime',
        'processed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'mode_chosen' => 'boolean',
        'auto_attempts' => 'integer',
        'requeue_attempts' => 'integer',
        'processing_started_at' => 'datetime',
        'previous_state' => 'array',
    ];

    protected $guarded = ['id'];

    protected $hidden = ['verification_token'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function isConfirmed(): bool
    {
        return $this->status === ErasureRequest::STATUS_USER_CONFIRMED && $this->user_confirmed_at;
    }

    public function isCancelled(): bool
    {
        return $this->status === ErasureRequest::STATUS_CANCELLED || $this->cancelled_at;
    }

    public function isInProgress(): bool
    {
        return $this->status === self::STATUS_PROCESSING
            || ($this->status === self::STATUS_MANUAL && $this->processed_at === null);
    }

    /**
     * Snapshot only the columns overwritten by an admin deletion; member fields
     * such as reason and user_confirmed_at stay untouched on the row.
     *
     * @return array<string, mixed>
     */
    public function snapshotForRestore(): array
    {
        return [
            'status' => $this->getRawOriginal('status'),
            'created_at' => $this->getRawOriginal('created_at'),
            'cancelled_at' => $this->getRawOriginal('cancelled_at'),
            'processed_by' => $this->getRawOriginal('processed_by'),
            'processor_comment' => $this->getRawOriginal('processor_comment'),
            'processed_at' => $this->getRawOriginal('processed_at'),
            'processed_mode' => $this->getRawOriginal('processed_mode'),
            'mode_chosen' => (bool) $this->getRawOriginal('mode_chosen'),
            'auto_attempts' => (int) ($this->getRawOriginal('auto_attempts') ?? 0),
        ];
    }

    /**
     * Whether it has been in progress for so long that its job was probably lost,
     * for example because PHP was killed while running it.
     */
    public function isStale(): bool
    {
        return $this->isInProgress()
            && $this->processing_started_at !== null
            && $this->processing_started_at->lte(Carbon::now()->subHours(self::STALE_PROCESSING_HOURS));
    }

    /**
     * A moderator's decision is kept, so that the scheduled task doesn't apply the
     * default action instead.
     *
     * @param Carbon|null $startedBefore Processing that started later isn't released, as
     *                                   it belongs to another job. By default, when this
     *                                   copy of the request says it started.
     */
    public function releaseProcessing(int $minAutoAttempts = 0, ?Carbon $startedBefore = null): bool
    {
        $startedBefore ??= $this->processing_started_at;

        $processing = static::query()
            ->whereKey($this->id)
            ->where('status', self::STATUS_PROCESSING)
            ->whereNull('processed_at')
            ->when($startedBefore, fn (Builder $query) => $query->where('processing_started_at', '<=', $startedBefore));

        $released = [
            'status' => self::STATUS_USER_CONFIRMED,
            'processing_started_at' => null,
            'requeue_attempts' => 0,
        ];

        if ($minAutoAttempts > 0) {
            $released['auto_attempts'] = max((int) $this->auto_attempts, $minAutoAttempts);
        }

        $updated = (clone $processing)->where('mode_chosen', true)->update($released)
            ?: $processing->where('mode_chosen', false)->update($released + ['processed_mode' => null, 'processor_comment' => null]);

        if ($updated > 0) {
            $this->refresh();

            return true;
        }

        return $this->getConnection()->transaction(function () use ($minAutoAttempts, $startedBefore): bool {
            /** @var self|null $current */
            $current = static::query()
                ->whereKey($this->id)
                ->where('status', self::STATUS_MANUAL)
                ->whereNull('processed_at')
                ->when($startedBefore, fn (Builder $query) => $query->where('processing_started_at', '<=', $startedBefore))
                ->lockForUpdate()
                ->first();

            if (! $current) {
                return false;
            }

            $rawPrevious = $current->getRawOriginal('previous_state');

            if ($rawPrevious !== null && $rawPrevious !== '') {
                $previous = json_decode((string) $rawPrevious, true);

                if (! is_array($previous) || ! isset($previous['status'])) {
                    // Never treat an unreadable snapshot as "no earlier request".
                    resolve(LoggerInterface::class)->error(
                        sprintf('Could not decode previous_state for manual erasure request #%d.', $current->id),
                        ['erasure_request_id' => $current->id]
                    );

                    if ($current->user_confirmed_at !== null) {
                        static::query()->whereKey($current->id)->update([
                            'status' => self::STATUS_USER_CONFIRMED,
                            'processed_by' => null,
                            'processed_mode' => null,
                            'processor_comment' => null,
                            'processing_started_at' => null,
                            'requeue_attempts' => 0,
                            'auto_attempts' => max((int) $current->auto_attempts, $minAutoAttempts),
                        ]);
                        $this->refresh();

                        return true;
                    }

                    return false;
                }

                $processedBy = $previous['processed_by'] ?? null;
                if ($processedBy !== null && ! User::query()->whereKey($processedBy)->exists()) {
                    $processedBy = null;
                }

                $restore = [
                    'status' => $previous['status'],
                    'created_at' => $previous['created_at'] ?? $current->getRawOriginal('created_at'),
                    'cancelled_at' => $previous['cancelled_at'] ?? null,
                    'processed_by' => $processedBy,
                    'processor_comment' => $previous['processor_comment'] ?? null,
                    'processed_at' => $previous['processed_at'] ?? null,
                    'processed_mode' => $previous['processed_mode'] ?? null,
                    'mode_chosen' => (bool) ($previous['mode_chosen'] ?? false),
                    'auto_attempts' => $previous['status'] === self::STATUS_USER_CONFIRMED
                        ? max((int) ($previous['auto_attempts'] ?? 0), $minAutoAttempts)
                        : (int) ($previous['auto_attempts'] ?? 0),
                    'processing_started_at' => null,
                    'requeue_attempts' => 0,
                    'previous_state' => null,
                ];

                static::query()->whereKey($current->id)->update($restore);
                $this->refresh();

                return true;
            }

            // Keep the row in STATUS_CANCELLED rather than deleting it so any
            // failed queue job referencing this model still unserializes cleanly
            // on retry without blocking the member from creating a new request.
            static::query()->whereKey($current->id)->update([
                'status' => self::STATUS_CANCELLED,
                'cancelled_at' => Carbon::now(),
                'processed_at' => null,
                'processed_by' => null,
                'processed_mode' => null,
                'processor_comment' => null,
                'processing_started_at' => null,
                'requeue_attempts' => 0,
                'previous_state' => null,
            ]);
            $this->refresh();

            return true;
        });
    }
}
