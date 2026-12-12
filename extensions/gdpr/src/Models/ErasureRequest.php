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
 * @property int         $failure_count
 */
class ErasureRequest extends AbstractModel
{
    use ScopeVisibilityTrait;

    const STATUS_AWAITING_USER_CONFIRMATION = 'awaiting_user_confirmation';
    const STATUS_USER_CONFIRMED = 'user_confirmed';
    const STATUS_CANCELLED = 'cancelled';
    const STATUS_PROCESSED = 'processed';
    const STATUS_MANUAL = 'manual';

    const MODE_ANONYMIZATION = 'anonymization';
    const MODE_DELETION = 'deletion';

    protected $table = 'gdpr_erasure';

    protected $casts = [
        'created_at' => 'datetime',
        'user_confirmed_at' => 'datetime',
        'processed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'failure_count' => 'integer',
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

    public function isProcessing(): bool
    {
        return $this->processed_at && ! $this->isCancelled()
            && in_array($this->status, [self::STATUS_PROCESSED, self::STATUS_MANUAL], true);
    }

    public function isCancelled(): bool
    {
        return $this->status === ErasureRequest::STATUS_CANCELLED || $this->cancelled_at;
    }
}
