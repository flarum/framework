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
use Flarum\Database\Eloquent\Collection;
use Flarum\Database\TransientDatabaseErrors;
use Flarum\Database\ScopeVisibilityTrait;
use Flarum\Formatter\Formattable;
use Flarum\Formatter\HasFormattedContent;
use Flarum\Foundation\EventGeneratorTrait;
use Flarum\Group\Group;
use Flarum\Messages\Notification\MessageLikedBlueprint;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Expression;

/**
 * @property int $id
 * @property int $dialog_id
 * @property int|null $user_id
 * @property string $type
 * @property string $content
 * @property string|null $ip_address
 * @property int|Expression $number
 * @property \Carbon\Carbon $created_at
 * @property \Carbon\Carbon $updated_at
 * @property \Carbon\Carbon|null $edited_at
 * @property int|null $edited_user_id
 * @property \Carbon\Carbon|null $hidden_at
 * @property int|null $hidden_user_id
 * @property-read Dialog|null $dialog
 * @property-read User|null $user
 * @property-read User|null $editedUser
 * @property-read User|null $hiddenUser
 * @property-read Collection<int, User> $mentionsUsers
 * @property-read Collection<int, Post> $mentionsPosts
 * @property-read Collection<int, Group> $mentionsGroups
 * @property-read Collection<int, Tag> $mentionsTags
 * @property-read Collection<int, User> $likes
 */
class DialogMessage extends AbstractModel implements Formattable
{
    use EventGeneratorTrait;
    use ScopeVisibilityTrait;
    use HasFormattedContent;

    protected $table = 'dialog_messages';

    /** Something a member wrote. */
    public const COMMENT = 'comment';

    /** A notice: a member has left the group. */
    public const USER_LEFT = 'userLeft';

    /** A notice: a member has named the group, or taken its name away. */
    public const RENAMED = 'renamed';

    /** A notice: a member brought people into the group. Data: `{"users": [ids]}`. */
    public const USERS_ADDED = 'usersAdded';

    /** A notice: a member took people out of the group. Data: `{"users": [ids]}`. */
    public const USERS_REMOVED = 'usersRemoved';

    /** A notice: a member brought recipient Groups into the group. Data: `{"groups": [ids]}`. */
    public const GROUPS_ADDED = 'groupsAdded';

    /** A notice: a member took recipient Groups out of the group. Data: `{"groups": [ids]}`. */
    public const GROUPS_REMOVED = 'groupsRemoved';

    /** Notices of who is in the group, which nobody waits after. */
    public const MEMBERSHIP_NOTICES = [self::USER_LEFT, self::USERS_ADDED, self::USERS_REMOVED, self::GROUPS_ADDED, self::GROUPS_REMOVED];

    public $timestamps = true;

    protected $guarded = [];

    protected $casts = [
        'dialog_id' => 'integer',
        'user_id' => 'integer',
        'number' => 'integer',
        'edited_at' => 'datetime',
        'edited_user_id' => 'integer',
        'hidden_at' => 'datetime',
        'hidden_user_id' => 'integer',
    ];

    public static function boot()
    {
        parent::boot();

        static::creating(function (self $message): void {
            $db = static::getConnectionResolver()->connection();

            $message->number = new Expression('('.
                $db->table('dialog_messages', 'dm')
                    ->whereRaw($db->getTablePrefix().'dm.dialog_id = '.intval($message->dialog_id))
                    ->selectRaw('COALESCE(MAX('.$db->getTablePrefix().'dm.number), 0) + 1')
                    ->toSql()
                .')');
        });

        static::deleted(function (self $message): void {
            if (self::$deletesNotifications) {
                self::deleteNotificationsAbout([$message->id]);
            }

            $dialog = $message->dialog;

            if (! $dialog) {
                return;
            }

            if ($dialog->messages()->doesntExist()) {
                $dialog->delete();

                return;
            }

            // Both columns are declared with nullOnDelete(), so by the time this
            // runs the database may already have set whichever one pointed at
            // this message to null. Unless the dialog happened to be loaded
            // before the delete, reading it back gives null rather than the id
            // being looked for, so a pointer that is missing is treated as one
            // that needs recomputing. That also repairs dialogs left pointing at
            // nothing by earlier deletions.
            if ($dialog->first_message_id === null || $dialog->first_message_id === $message->id) {
                if ($first = $dialog->messages()->oldest('id')->first()) {
                    $dialog->setFirstMessage($first);
                }
            }

            if ($dialog->last_message_id === null || $dialog->last_message_id === $message->id) {
                if ($last = $dialog->messages()->latest('id')->first()) {
                    $dialog->setLastMessage($last);
                }
            }

            if ($dialog->isDirty()) {
                $dialog->save();
            }
        });
    }

    /**
     * Messages sent to a dialog at the same moment queue for its row, as posts
     * do for their discussion's: see Post::insertAndSetId().
     */
    protected function insertAndSetId(Builder $query, $attributes)
    {
        $db = $this->getConnection();

        if ($db->getDriverName() === 'sqlite' || ! ($attributes['number'] ?? null) instanceof Expression) {
            return parent::insertAndSetId($query, $attributes);
        }

        return $db->transaction(function () use ($db, $query, $attributes) {
            $firstMessageId = $db->table('dialogs')->where('id', $this->dialog_id)->lockForUpdate()->value('first_message_id');

            if (! $firstMessageId && $db->table('dialog_messages')->where('dialog_id', $this->dialog_id)->doesntExist()) {
                $attributes['number'] = 1;
            }

            return parent::insertAndSetId($query, $attributes);
        }, TransientDatabaseErrors::TRANSACTION_ATTEMPTS);
    }

    /** Off while a caller deleting many messages deletes their notifications itself. */
    protected static bool $deletesNotifications = true;

    /**
     * Run a callback that deletes messages whose notifications are already gone,
     * without each deletion looking for them again.
     */
    public static function withoutDeletingNotifications(callable $callback): void
    {
        $previous = self::$deletesNotifications;
        self::$deletesNotifications = false;

        try {
            $callback();
        } finally {
            self::$deletesNotifications = $previous;
        }
    }

    /**
     * Delete the notifications about these messages. By type name as well as
     * by the registered types: flarum/likes may be disabled now, leaving its
     * alerts unregistered but still there.
     *
     * @param int[]|\Illuminate\Contracts\Database\Query\Builder $ids
     */
    public static function deleteNotificationsAbout(array|QueryBuilder $ids): void
    {
        $types = array_keys(array_filter(Notification::getSubjectModels(), fn (string $model): bool => is_a(self::class, $model, true)));
        $types[] = MessageLikedBlueprint::getType();

        Notification::query()
            ->whereIn('type', array_unique($types))
            ->whereIn('subject_id', $ids)
            ->delete();
    }

    /** Written by a member, rather than a notice of something that happened. */
    public function isComment(): bool
    {
        return ($this->type ?? self::COMMENT) === self::COMMENT;
    }

    /** Deleted, in a way that can be undone. */
    public function isHidden(): bool
    {
        return $this->hidden_at !== null;
    }

    /**
     * Change what the message says. Nothing changes, and nobody is told, when
     * the content is the same.
     */
    public function revise(string $content, User $actor): static
    {
        if ($this->content !== $content) {
            $oldContent = $this->content ?? '';

            $this->setContentAttribute($content, $actor);

            $this->edited_at = Carbon::now();
            $this->edited_user_id = $actor->id;

            $this->raise(new DialogMessage\Event\Revised($this, $actor, $oldContent));
        }

        return $this;
    }

    public function hide(?User $actor = null): static
    {
        if (! $this->hidden_at) {
            $this->hidden_at = Carbon::now();
            $this->hidden_user_id = $actor?->id;

            $this->raise(new DialogMessage\Event\Hidden($this, $actor));
        }

        return $this;
    }

    public function restore(?User $actor = null): static
    {
        if ($this->hidden_at !== null) {
            $this->hidden_at = null;
            $this->hidden_user_id = null;

            $this->raise(new DialogMessage\Event\Restored($this, $actor));
        }

        return $this;
    }

    /**
     * What a notice says happened, as it was posted. Empty for a comment.
     */
    public function eventData(): array
    {
        return $this->isComment() ? [] : (array) json_decode($this->parsed_content ?? '{}', true);
    }

    public function dialog(): BelongsTo
    {
        return $this->belongsTo(Dialog::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function editedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_user_id');
    }

    public function hiddenUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hidden_user_id');
    }

    public function mentionsUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'dialog_message_mentions_user', 'dialog_message_id', 'mentions_user_id');
    }

    public function mentionsPosts(): BelongsToMany
    {
        return $this->belongsToMany(Post::class, 'dialog_message_mentions_post', 'dialog_message_id', 'mentions_post_id');
    }

    public function mentionsGroups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class, 'dialog_message_mentions_group', 'dialog_message_id', 'mentions_group_id');
    }

    public function mentionsTags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'dialog_message_mentions_tag', 'dialog_message_id', 'mentions_tag_id');
    }

    /** Who liked the message, with flarum/likes enabled. */
    public function likes(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'dialog_message_likes', 'dialog_message_id', 'user_id');
    }
}
