<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\Database\ScopeVisibilityTrait;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

/**
 * A member's report of a private message to moderators, with flarum/flags.
 *
 * @property int $id
 * @property int $dialog_message_id
 * @property int $user_id
 * @property string|null $reason
 * @property string|null $reason_detail
 * @property array{messages: list<array{id: int, number: int, userId: int|null, createdAt: string, editedAt: string|null, contentHtml: string, reported: bool}>} $snapshot
 * @property string $excerpt
 * @property Carbon $created_at
 *
 * @property-read DialogMessage $message
 * @property-read User $user
 * @property-read User|null $author
 */
class DialogMessageFlag extends AbstractModel
{
    use ScopeVisibilityTrait;

    public const FLAG_PERMISSION = 'dialog.flagMessages';

    /** Who may read reports, and dismiss them: no group to begin with, so admins. */
    public const VIEW_PERMISSION = 'dialog.viewFlags';

    /** At most this many messages before the reported one, and as many after, when the reporter shares them. */
    public const CONTEXT = 5;

    protected $table = 'dialog_message_flags';

    public $timestamps = true;

    public const UPDATED_AT = null;

    protected $casts = [
        'dialog_message_id' => 'integer',
        'user_id' => 'integer',
        'snapshot' => 'array',
        'created_at' => 'datetime',
    ];

    /** Whether the table exists: it is only created with flarum/flags. */
    public static function stored(): bool
    {
        return (new self())->getConnection()->getSchemaBuilder()->hasTable('dialog_message_flags');
    }

    public static function existIn(Dialog $dialog): bool
    {
        return self::stored()
            && self::query()->whereIn('dialog_message_id', $dialog->messages()->select('id')->toBase())->exists();
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(DialogMessage::class, 'dialog_message_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Who wrote the reported message: loaded through it, without its reader having to see it. */
    public function author(): HasOneThrough
    {
        return $this->hasOneThrough(User::class, DialogMessage::class, 'id', 'id', 'dialog_message_id', 'user_id');
    }
}
