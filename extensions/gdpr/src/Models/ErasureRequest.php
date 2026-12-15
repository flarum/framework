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
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
 * @property Carbon|null $cancelled_at
 * @property string|null $confirmation_ip
 * @property int         $auto_attempts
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

    public const MODE_ANONYMIZATION = 'anonymization';
    public const MODE_DELETION = 'deletion';

    protected $table = 'gdpr_erasure';

    protected $casts = [
        'created_at' => 'datetime',
        'user_confirmed_at' => 'datetime',
        'processed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'auto_attempts' => 'integer',
        'processing_started_at' => 'datetime',
        'previous_state' => 'array',
    ];

    protected $guarded = ['id'];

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
     * Capture the current persisted state so a failed manual admin deletion
     * can restore any pre-existing member or processed request intact.
     *
     * @return array<string, mixed>
     */
    public function snapshotForRestore(): array
    {
        return [
            'status' => $this->getRawOriginal('status'),
            'created_at' => $this->getRawOriginal('created_at'),
            'user_confirmed_at' => $this->getRawOriginal('user_confirmed_at'),
            'cancelled_at' => $this->getRawOriginal('cancelled_at'),
            'verification_token' => $this->getRawOriginal('verification_token'),
            'reason' => $this->getRawOriginal('reason'),
            'confirmation_ip' => $this->getRawOriginal('confirmation_ip'),
            'processed_by' => $this->getRawOriginal('processed_by'),
            'processor_comment' => $this->getRawOriginal('processor_comment'),
            'processed_at' => $this->getRawOriginal('processed_at'),
            'processed_mode' => $this->getRawOriginal('processed_mode'),
            'auto_attempts' => (int) ($this->getRawOriginal('auto_attempts') ?? 0),
        ];
    }

    /**
     * Release a request stuck in STATUS_PROCESSING back to STATUS_USER_CONFIRMED,
     * or roll back an uncompleted STATUS_MANUAL request to its prior state (or
     * delete the row when no member request existed beforehand).
     */
    public function releaseProcessing(): bool
    {
        $updated = static::query()
            ->whereKey($this->id)
            ->where('status', self::STATUS_PROCESSING)
            ->whereNull('processed_at')
            ->update([
                'status' => self::STATUS_USER_CONFIRMED,
                'processed_by' => null,
                'processed_mode' => null,
                'processor_comment' => null,
                'processing_started_at' => null,
            ]);

        if ($updated > 0) {
            $this->status = self::STATUS_USER_CONFIRMED;
            $this->processed_by = null;
            $this->processed_mode = null;
            $this->processor_comment = null;
            $this->processing_started_at = null;
            $this->syncOriginalAttributes([
                'status',
                'processed_by',
                'processed_mode',
                'processor_comment',
                'processing_started_at',
            ]);

            return true;
        }

        return $this->getConnection()->transaction(function (): bool {
            /** @var self|null $current */
            $current = static::query()
                ->whereKey($this->id)
                ->where('status', self::STATUS_MANUAL)
                ->whereNull('processed_at')
                ->lockForUpdate()
                ->first();

            if (! $current) {
                return false;
            }

            $previous = $current->previous_state;

            if (is_array($previous) && isset($previous['status'])) {
                $processedBy = $previous['processed_by'] ?? null;
                if ($processedBy !== null && ! User::query()->whereKey($processedBy)->exists()) {
                    $processedBy = null;
                }

                $restore = [
                    'status' => $previous['status'],
                    'created_at' => $previous['created_at'] ?? $current->getRawOriginal('created_at'),
                    'user_confirmed_at' => $previous['user_confirmed_at'] ?? null,
                    'cancelled_at' => $previous['cancelled_at'] ?? null,
                    'verification_token' => $previous['verification_token'] ?? null,
                    'reason' => $previous['reason'] ?? null,
                    'confirmation_ip' => $previous['confirmation_ip'] ?? null,
                    'processed_by' => $processedBy,
                    'processor_comment' => $previous['processor_comment'] ?? null,
                    'processed_at' => $previous['processed_at'] ?? null,
                    'processed_mode' => $previous['processed_mode'] ?? null,
                    'auto_attempts' => (int) ($previous['auto_attempts'] ?? 0),
                    'processing_started_at' => null,
                    'previous_state' => null,
                ];

                static::query()->whereKey($current->id)->update($restore);
                $this->refresh();

                return true;
            }

            $current->delete();
            $this->exists = false;

            return true;
        });
    }
}
