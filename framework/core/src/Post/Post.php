<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Post;

use Flarum\Database\AbstractModel;
use Flarum\Database\ScopeVisibilityTrait;
use Flarum\Discussion\Discussion;
use Flarum\Foundation\EventGeneratorTrait;
use Flarum\Notification\Notification;
use Flarum\Post\Event\Deleted;
use Flarum\Post\Event\DeletingPosts;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Arr;

/**
 * @property int $id
 * @property int $discussion_id
 * @property int|Expression $number
 * @property \Carbon\Carbon $created_at
 * @property int|null $user_id
 * @property string|null $type
 * @property string|null $content
 * @property \Carbon\Carbon|null $edited_at
 * @property int|null $edited_user_id
 * @property \Carbon\Carbon|null $hidden_at
 * @property int|null $hidden_user_id
 * @property string $ip_address
 * @property bool $is_private
 * @property string|null $created_via
 * @property string|null $created_via_name
 * @property-read Discussion|null $discussion
 * @property-read User|null $user
 * @property-read User|null $editedUser
 * @property-read User|null $hiddenUser
 */
class Post extends AbstractModel
{
    use EventGeneratorTrait;
    use ScopeVisibilityTrait;
    use HasFactory;

    protected $table = 'posts';

    protected $casts = [
        'id' => 'integer',
        'discussion_id' => 'integer',
        'number' => 'integer',
        'user_id' => 'integer',
        'edited_user_id' => 'integer',
        'hidden_user_id' => 'integer',
        'is_private' => 'boolean',
        'created_at' => 'datetime',
        'edited_at' => 'datetime',
        'hidden_at' => 'datetime'
    ];

    /**
     * A map of post types, as specified in the `type` column, to their
     * classes.
     *
     * @var array<string, class-string<Post>>
     */
    protected static array $models = [];

    /**
     * The type of post this is, to be stored in the posts table.
     *
     * Should be overwritten by subclasses with the value that is
     * to be stored in the database, which will then be used for
     * mapping the hydrated model instance to the proper subtype.
     */
    public static string $type = '';

    /**
     * How many times a write that competes with a per-post counter is attempted.
     *
     * @see self::conflictAttempts()
     */
    public const int CONFLICT_ATTEMPTS = 3;

    /**
     * The attributes that decide whether a post is visible. A change to one of
     * them is saved under the discussion lock.
     *
     * @var list<string>
     */
    protected static array $visibilityAttributes = ['is_private'];

    /**
     * Whether the current save already holds the discussion lock.
     */
    protected bool $discussionLocked = false;

    public static function boot()
    {
        parent::boot();

        // When a post is created, set its type according to the value of the
        // subclass. Also give it an auto-incrementing number within the
        // discussion.
        static::creating(function (self $post) {
            $post->type = $post::$type;

            $db = static::getConnectionResolver()->connection();

            $post->number = new Expression('('.
                $db->table('posts', 'pn')
                    ->whereRaw($db->getTablePrefix().'pn.discussion_id = '.intval($post->discussion_id))
                    ->selectRaw('COALESCE(MAX('.$db->getTablePrefix().'pn.number), 0) + 1')
                    ->toSql()
            .')');
        });

        static::created(function (self $post) {
            $post->refresh();
            $post->discussion->save();
        });

        static::deleted(function (self $post) {
            $post->raise(new Deleted($post));

            Notification::whereSubject($post)->delete();
        });

        static::addGlobalScope(new RegisteredTypesScope);
    }

    public function delete()
    {
        if (! $this->exists) {
            return parent::delete();
        }

        $post = $this->newModelQuery()->whereKey($this->getKey());
        $discussionId = $this->discussion_id ?? (clone $post)->value('discussion_id');
        if ($discussionId === null) {
            return false;
        }

        $db = $this->getConnection();
        $pendingEvents = $this->pendingEvents;
        $callbacks = $this->afterDeleteCallbacks;

        for ($attempt = 0; $attempt < self::conflictAttempts($db); $attempt++) {
            $moved = false;

            $deleted = self::deleteWithEvents(
                $post,
                fn () => parent::delete(),
                [],
                function () use ($post, $db, $pendingEvents, $callbacks, &$discussionId, &$moved) {
                    $this->exists = true;
                    $this->pendingEvents = $pendingEvents;
                    $this->afterDeleteCallbacks = $callbacks;

                    // Checking the current row by primary key avoids using a
                    // stale discussion from the model or an earlier snapshot.
                    $stored = (clone $post)->lockForUpdate()->first(['discussion_id']);
                    if ($stored === null) {
                        return false;
                    }

                    if ((int) $stored->discussion_id !== (int) $discussionId) {
                        $discussionId = $stored->discussion_id;
                        $moved = true;

                        return false;
                    }

                    if ((int) $this->discussion_id !== (int) $discussionId) {
                        $this->discussion_id = $discussionId;
                        $this->unsetRelation('discussion');
                    }

                    // Restore the model even when an enclosing transaction
                    // rolls back after this savepoint succeeds.
                    $db->afterRollBack(function () use ($pendingEvents, $callbacks) {
                        $this->exists = true;
                        $this->pendingEvents = $pendingEvents;
                        $this->afterDeleteCallbacks = $callbacks;
                    });

                    return true;
                },
                [(int) $discussionId],
            );

            if (! $moved) {
                return $deleted;
            }
        }

        // An enclosing transaction may still hold the post lock. Retaking
        // the new discussion lock here would reverse the lock order.
        throw new \RuntimeException('The post changed discussions while it was being deleted.');
    }

    public function save(array $options = [])
    {
        // Privacy checkers derive is_private during saving. Lock before they
        // run so updated listeners see the correct visibility transition.
        if (! $this->exists || ! $this->visibilityIsDirty()) {
            return parent::save($options);
        }

        return $this->saveWithVisibilityLock(fn () => parent::save($options));
    }

    protected function performUpdate(Builder $query)
    {
        // A saving listener may have changed visibility after save() checked.
        if (! $this->discussionLocked && $this->visibilityIsDirty()) {
            return $this->saveWithVisibilityLock(fn () => parent::performUpdate($query));
        }

        return parent::performUpdate($query);
    }

    protected function saveWithVisibilityLock(\Closure $save): bool
    {
        // A failed attempt can sync the original attributes, raise events
        // and drain callbacks. Replay the same change against the next lock.
        $attributes = $this->getAttributes();
        $original = $this->original;
        $changes = $this->changes;
        $events = $this->pendingEvents;
        $callbacks = $this->afterSaveCallbacks;

        return $this->withDiscussionLock(function () use ($save, $attributes, $original, $changes, $events, $callbacks) {
            $this->setRawAttributes($attributes);
            $this->original = $original;
            $this->changes = $changes;
            $this->pendingEvents = $events;
            $this->afterSaveCallbacks = $callbacks;
            $this->discussionLocked = true;

            try {
                $this->syncOriginalFromLock();

                return $save();
            } finally {
                $this->discussionLocked = false;
            }
        }, self::conflictAttempts($this->getConnection()));
    }

    protected function visibilityIsDirty(): bool
    {
        return $this->isDirty(static::$visibilityAttributes);
    }

    /**
     * Register an attribute that decides whether a post is visible, so that
     * changing it is saved under the discussion lock. Use
     * {@see \Flarum\Extend\Post::visibilityAttribute()}.
     *
     * A change made in an `updating` listener is not covered by the lock.
     *
     * @internal
     */
    public static function registerVisibilityAttribute(string $attribute): void
    {
        if (! in_array($attribute, static::$visibilityAttributes, true)) {
            static::$visibilityAttributes[] = $attribute;
        }
    }

    /**
     * Re-read the row under the discussion lock and treat it as the original.
     *
     * The lock can be granted after a wait, by which time the loaded row is out
     * of date. Listeners that compare against `getOriginal()` need the state
     * the change is made against. Attributes this save sets are kept; every
     * other column takes the locked row's value, so the save does not write
     * back a stale one.
     *
     * `setRawAttributes()` also drops the cast caches, which `save()` would
     * otherwise merge back over the row.
     */
    protected function syncOriginalFromLock(): void
    {
        $intended = $this->getDirty();
        $stored = $this->newModelQuery()->whereKey($this->getKey())->lockForUpdate()->first();

        if ($stored !== null) {
            $this->setRawAttributes(array_merge($stored->getAttributes(), $intended));
            $this->original = $stored->getAttributes();
        }
    }

    /**
     * Run a post mutation with its discussion locked before the post.
     *
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    public function withDiscussionLock(\Closure $callback, int $attempts = 1): mixed
    {
        $db = $this->getConnection();

        // Partial models can omit the foreign key. Find it before opening
        // our transaction so the lookup cannot open its read view.
        $discussionId = $this->discussion_id ?? $this->newModelQuery()->whereKey($this->getKey())->value('discussion_id');

        return $db->transaction(function () use ($db, $callback, $discussionId) {
            if ($discussionId !== null) {
                $db->table('discussions')->where('id', $discussionId)->lockForUpdate()->first(['id']);
            }

            return $callback();
        }, $attempts);
    }

    /**
     * Attempts for a transaction whose writes can collide with any per-post
     * counter an extension maintains.
     *
     * Another request can commit a change to the counter's row between our
     * reads and our write. MariaDB 11.6+ reports that as a deadlock (1213) or
     * "record has changed since last read" (1020) instead of waiting, so the
     * write has to be retried. Retrying only helps on the outermost
     * transaction: InnoDB rolls the whole transaction back on a deadlock, so a
     * nested retry would repeat a savepoint inside a transaction that is gone.
     */
    public static function conflictAttempts(ConnectionInterface $connection): int
    {
        return $connection->transactionLevel() === 0 ? self::CONFLICT_ATTEMPTS : 1;
    }

    /**
     * Delete posts in one transaction, with the discussions they belong to
     * locked first and the {@see DeletingPosts} listeners run before the delete.
     *
     * Listeners may run once per retry attempt, so they must be idempotent.
     *
     * @internal
     *
     * @template T
     * @param Builder<Post> $posts A single-table, unpaginated filter on posts. Without
     *                             `$discussionIds` it is limited to the discussions that were locked.
     * @param \Closure(\Illuminate\Database\Query\Builder): T $delete Delete the posts the given query selects,
     *                               or return false to cancel, which rolls back what the listeners wrote.
     * @param list<int> $userIds Other users to lock alongside those requested by deletion listeners.
     * @param (\Closure(): (void|bool))|null $beforeAttempt Run after locking the discussions,
     *                                before notifying listeners. Returning false cancels the attempt.
     * @param list<int>|null $discussionIds The discussions the posts belong to, when the caller knows them.
     * @return T|false
     */
    public static function deleteWithEvents(Builder $posts, \Closure $delete, array $userIds = [], ?\Closure $beforeAttempt = null, ?array $discussionIds = null): mixed
    {
        $query = $posts->toBase();
        if ($query->from !== 'posts' || $query->limit !== null || $query->offset !== null ||
            $query->orders || $query->joins || $query->groups || $query->havings || $query->unions ||
            $query->groupLimit || $query->distinct) {
            throw new \InvalidArgumentException('Post deletion requires an unordered, unpaginated query on posts.');
        }

        $db = $query->getConnection();
        $cancelled = new \Exception('Post deletion was cancelled.');

        try {
            return $db->transaction(function () use ($query, $db, $delete, $userIds, $beforeAttempt, $discussionIds, $cancelled) {
                $scoped = clone $query;

                // Lock each discussion the posts belong to before its posts. A post
                // whose discussion row is already gone has no discussion to lock,
                // and is still deleted below rather than being left behind.
                if ($discussionIds === null) {
                    $found = (clone $query)->select('posts.discussion_id')->distinct()->pluck('discussion_id')
                        ->map(fn ($id) => $id === null ? null : (int) $id)->all();
                    $discussionIds = array_values(array_filter($found, fn ($id) => $id !== null));

                    // Only the posts in the discussions that are locked below
                    // are deleted, not ones that arrived in other discussions.
                    $scoped->where(function ($group) use ($discussionIds, $found) {
                        $group->whereIn('posts.discussion_id', $discussionIds);

                        if (count($found) !== count($discussionIds)) {
                            $group->orWhereNull('posts.discussion_id');
                        }
                    });
                }

                if ($discussionIds !== []) {
                    $db->table('discussions')
                        ->whereIn('id', $discussionIds)
                        ->orderBy('id')->lockForUpdate()->pluck('id');
                }

                if ($beforeAttempt !== null && $beforeAttempt() === false) {
                    return false;
                }

                $deleted = (clone $scoped)->select('posts.id');

                $event = new DeletingPosts($db, $deleted, $userIds);
                resolve(Dispatcher::class)->dispatch($event);
                $event->acquireUserLocks();

                $result = $delete(clone $deleted);

                if ($result === false) {
                    // Roll back what the listeners wrote.
                    throw $cancelled;
                }

                $event->complete();

                return $result;
            }, self::conflictAttempts($db));
        } catch (\Exception $e) {
            if ($e === $cancelled) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * Determine whether this post is visible to the given user.
     */
    public function isVisibleTo(User $user): bool
    {
        return (bool) $this->newQuery()->whereVisibleTo($user)->find($this->id);
    }

    /**
     * Scope a query over one discussion's posts to those visible to the user,
     * where the caller has already established that the DISCUSSION is visible.
     *
     * Applies the same registered `view` scopers as whereVisibleTo(), but lets
     * scopers implementing {@see Access\ScopesPostVisibilityWithinDiscussion}
     * take their fast path: discussion-level access checks are evaluated once
     * in PHP instead of as per-row subqueries, whose cost grows with the size
     * of the discussion. Only meaningful when the query is restricted to the
     * given discussion's posts.
     */
    public function scopeWhereVisibleToInDiscussion(Builder $query, User $actor, Discussion $discussion): Builder
    {
        foreach (array_reverse(array_merge([static::class], class_parents($this))) as $class) {
            foreach (Arr::get(static::$visibilityScopers, "$class.*", []) as $scoper) {
                if ($scoper instanceof Access\ScopesPostVisibilityWithinDiscussion) {
                    $scoper->withinDiscussion($actor, $query, $discussion);
                } else {
                    $scoper($actor, $query, 'view');
                }
            }
            foreach (Arr::get(static::$visibilityScopers, "$class.view", []) as $scoper) {
                if ($scoper instanceof Access\ScopesPostVisibilityWithinDiscussion) {
                    $scoper->withinDiscussion($actor, $query, $discussion);
                } else {
                    $scoper($actor, $query);
                }
            }
        }

        return $query;
    }

    public function discussion(): BelongsTo
    {
        return $this->belongsTo(Discussion::class);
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

    /**
     * Get all posts, regardless of their type, by removing the
     * `RegisteredTypesScope` global scope constraints applied on this model.
     */
    public function scopeAllTypes(Builder $query): Builder
    {
        return $query->withoutGlobalScopes();
    }

    /**
     * Create a new model instance according to the post's type.
     *
     * @param array $attributes
     * @param string|null $connection
     * @return static|object
     */
    public function newFromBuilder($attributes = [], $connection = null)
    {
        $attributes = (array) $attributes;

        if (! empty($attributes['type'])
            && isset(static::$models[$attributes['type']])
            && class_exists($class = static::$models[$attributes['type']])
        ) {
            /** @var Post $instance */
            $instance = new $class;
            $instance->exists = true;
            $instance->setRawAttributes($attributes, true);
            $instance->setConnection($connection ?: $this->connection);

            return $instance;
        }

        return parent::newFromBuilder($attributes, $connection);
    }

    public static function getModels(): array
    {
        return static::$models;
    }

    /**
     * @internal
     */
    public static function setModel(string $type, string $model): void
    {
        static::$models[$type] = $model;
    }
}
