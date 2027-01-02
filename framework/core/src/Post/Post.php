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
use Flarum\Database\TransientDatabaseErrors;
use Flarum\Discussion\Discussion;
use Flarum\Foundation\EventGeneratorTrait;
use Flarum\Notification\Notification;
use Flarum\Post\Event\Deleted;
use Flarum\User\User;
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

    public static function boot()
    {
        parent::boot();

        // When a post is created, set its type according to the value of the
        // subclass. Also give it an auto-incrementing number within the
        // discussion.
        static::creating(function (self $post): void {
            $post->type = $post::$type;

            $db = static::getConnectionResolver()->connection();

            $post->number = new Expression('('.
                $db->table('posts', 'pn')
                    ->whereRaw($db->getTablePrefix().'pn.discussion_id = '.intval($post->discussion_id))
                    ->selectRaw('COALESCE(MAX('.$db->getTablePrefix().'pn.number), 0) + 1')
                    ->toSql()
            .')');
        });

        static::created(function (self $post): void {
            $post->refresh();
            $post->discussion->save();
        });

        static::deleted(function (self $post): void {
            $post->raise(new Deleted($post));

            Notification::deleteMatching(Notification::whereSubject($post));
        });

        static::addGlobalScope(new RegisteredTypesScope);
    }

    /**
     * Without the lock, posts added to a discussion at the same moment deadlock
     * on MySQL and MariaDB, and take the same number on PostgreSQL. SQLite has
     * a single writer, and a transaction that starts with a read fails there
     * when another one writes before it does.
     */
    protected function insertAndSetId(Builder $query, $attributes)
    {
        $db = $this->getConnection();

        if ($db->getDriverName() === 'sqlite' || ! ($attributes['number'] ?? null) instanceof Expression) {
            return parent::insertAndSetId($query, $attributes);
        }

        return $db->transaction(function () use ($db, $query, $attributes) {
            $firstPostId = $db->table('discussions')->where('id', $this->discussion_id)->lockForUpdate()->value('first_post_id');

            // Looking for the highest number where there is none locks the end
            // of the index on MySQL and MariaDB, where every other new
            // discussion's first post goes too.
            if (! $firstPostId && $db->table('posts')->where('discussion_id', $this->discussion_id)->doesntExist()) {
                $attributes['number'] = 1;
            }

            return parent::insertAndSetId($query, $attributes);
        }, TransientDatabaseErrors::TRANSACTION_ATTEMPTS);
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
            $instance->mergeCasts($this->getQueryCasts());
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
