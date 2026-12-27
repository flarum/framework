<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages;

use Flarum\Database\AbstractModel;
use Flarum\Database\ScopeVisibilityTrait;
use Flarum\Foundation\EventGeneratorTrait;
use Flarum\Group\Group;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use InvalidArgumentException;

/**
 * @property int $id
 * @property int|null $first_message_id
 * @property int|null $last_message_id
 * @property \Carbon\Carbon|null $last_message_at
 * @property int|null $last_message_user_id
 * @property string $type
 * @property string|null $name
 * @property int|null $recipient_count
 * @property int|null $user_id
 * @property bool $anyone_can_reply
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, DialogMessage> $messages
 * @property-read \Illuminate\Database\Eloquent\Collection<int, User> $users
 * @property-read \Illuminate\Database\Eloquent\Collection<int, User> $directMembers
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Group> $groups
 * @property-read \Illuminate\Database\Eloquent\Collection<int, UserDialogState> $states
 * @property-read DialogMessage|null $firstMessage
 * @property-read DialogMessage|null $lastMessage
 * @property-read User|null $lastMessageUser
 * @property-read User|null $user
 * @property-read UserDialogState|null $state
 */
class Dialog extends AbstractModel
{
    use EventGeneratorTrait;
    use ScopeVisibilityTrait;

    protected $table = 'dialogs';

    protected $casts = [
        'first_message_id' => 'integer',
        'last_message_id' => 'integer',
        'last_message_at' => 'datetime',
        'anyone_can_reply' => 'boolean',
        'recipient_count' => 'integer',
        'user_id' => 'integer',
    ];

    public $timestamps = true;

    public const DIRECT = 'direct';

    public const GROUP = 'group';

    public static array $types = [self::DIRECT, self::GROUP];

    protected $guarded = [];

    protected static ?User $stateUser = null;

    /**
     * @return HasMany<DialogMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(DialogMessage::class);
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'dialog_user')->wherePivot('is_recipient', true)->wherePivotNull('left_at');
    }

    /**
     * For deciding who may write in a direct conversation: endpoints scope
     * users() to whom the actor may see. Must not get an API field, or they
     * would scope this too. Empty for a group.
     */
    public function directMembers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'dialog_user')
            ->wherePivot('is_recipient', true)
            ->wherePivotNull('left_at')
            ->whereExists(fn ($query) => $query->from('dialogs')
                ->whereColumn('dialogs.id', 'dialog_user.dialog_id')
                ->where('dialogs.type', self::DIRECT));
    }

    /**
     * @return BelongsToMany<Group, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'dialog_group');
    }

    public function states(): HasMany
    {
        return $this->hasMany(UserDialogState::class);
    }

    public function scopeUnread(Builder $query, User $actor): void
    {
        $connection = $query->getConnection();
        $latest = $connection->table('dialog_messages')->select('id')
            ->whereColumn('dialog_id', 'dialogs.id')->where('type', DialogMessage::COMMENT)
            ->where('id', '>', (int) $actor->marked_all_dialogs_read_id)
            ->orderByDesc('id')->limit(1);
        $read = $connection->table('dialog_user')->select('last_read_message_id')
            ->whereColumn('dialog_id', 'dialogs.id')->where('user_id', $actor->id);

        $query->whereRaw('('.$latest->toSql().') > COALESCE(('.$read->toSql().'), 0)', [
            ...$latest->getBindings(), ...$read->getBindings(),
        ]);
    }

    public function firstMessage(): BelongsTo
    {
        return $this->belongsTo(DialogMessage::class, 'first_message_id');
    }

    public function lastMessage(): BelongsTo
    {
        return $this->belongsTo(DialogMessage::class, 'last_message_id');
    }

    public function lastMessageUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_message_user_id');
    }

    /** Who started the conversation. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function state(?User $user = null): HasOne
    {
        $user = $user ?: static::$stateUser;

        return $this->hasOne(UserDialogState::class)->where('user_id', $user?->id);
    }

    public function setFirstMessage(DialogMessage $message): static
    {
        $this->created_at = $message->created_at;
        $this->first_message_id = $message->id;

        return $this;
    }

    public function setLastMessage(DialogMessage $message): static
    {
        $this->last_message_at = $message->created_at;
        $this->last_message_user_id = $message->user_id;
        $this->last_message_id = $message->id;

        return $this;
    }

    public static function for(DialogMessage $model, array $users): self
    {
        $otherUserId = array_values(array_diff($users, [$model->user_id]))[0] ?? null;

        if (! $otherUserId) {
            throw new InvalidArgumentException('Dialog must have at least two users');
        }

        return self::query()
            ->whereRelation('users', 'user_id', $model->user_id)
            ->whereRelation('users', 'user_id', $otherUserId)
            ->firstOrCreate([
                'type' => self::DIRECT,
            ], [
                'user_id' => $model->user_id,
            ]);
    }

    /**
     * A new group conversation, with no members yet.
     */
    public static function startGroup(User $starter): self
    {
        return self::query()->create(['type' => self::GROUP, 'user_id' => $starter->id]);
    }

    public function isGroup(): bool
    {
        return $this->type === self::GROUP;
    }

    /** Whether anyone is in it, by name or through a recipient Group. */
    public function hasMembers(): bool
    {
        return $this->users()->exists() || $this->groups()->exists();
    }

    /**
     * Delete a conversation nobody is in any more, with its messages: there is
     * no one left to read them. While any has open reports it stays, as those
     * would go with their messages before a moderator has seen to them.
     */
    public function deleteIfDeserted(): bool
    {
        return $this->getConnection()->transaction(function (): bool {
            // Locked before looking at anything: of the last member leaving and
            // the last report being dismissed at once, the second sees the first.
            $exists = self::query()->whereKey($this->id)->lockForUpdate()->first() !== null;

            if (! $exists || $this->hasMembers() || DialogMessageFlag::existIn($this)) {
                return false;
            }

            // Not left to the foreign key's cascade, which SQLite only honours
            // when told to. In one query: each message's own delete hook would
            // repair the pointers of a dialog going too, so their notifications
            // go here.
            DialogMessage::deleteNotificationsAbout($this->messages()->select('id')->toBase());
            $this->messages()->delete();
            $this->delete();

            return true;
        });
    }

    /**
     * These reports go with the user's account, or have by then. They may be
     * all that keeps conversations nobody is in, which go after it: until the
     * account is gone, the user may be in one still.
     *
     * @param Builder<DialogMessageFlag> $reports
     */
    public static function deleteDesertedAfter(User $user, Builder $reports): void
    {
        $dialogs = self::query()
            ->whereIn('id', DialogMessage::query()->select('dialog_id')
                ->whereIn('id', $reports->select('dialog_message_id')))
            ->get();

        $user->afterDelete(function () use ($dialogs) {
            foreach ($dialogs as $dialog) {
                $dialog->deleteIfDeserted();
            }
        });
    }

    public function recipient(?User $actor): ?User
    {
        return $this->users->first(fn (User $user): bool => $user->id !== $actor?->id);
    }

    public static function setStateUser(?User $user): void
    {
        static::$stateUser = $user;
    }

    public static function stateUser(): ?User
    {
        return static::$stateUser;
    }
}
