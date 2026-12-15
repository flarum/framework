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

    /**
     * Release a request stuck in STATUS_PROCESSING back to STATUS_USER_CONFIRMED
     * when its job fails before committing, clearing the failed attempt's actor,
     * mode and comment so a subsequent run starts from a clean state.
     */
    public function releaseProcessing(): void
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
            ]);

        if ($updated > 0) {
            $this->status = self::STATUS_USER_CONFIRMED;
            $this->processed_by = null;
            $this->processed_mode = null;
            $this->processor_comment = null;
            $this->syncOriginalAttributes(['status', 'processed_by', 'processed_mode', 'processor_comment']);
        }
    }
}
