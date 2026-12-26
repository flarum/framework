<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags;

use Flarum\Database\AbstractModel;
use Flarum\Database\ScopeVisibilityTrait;
use Flarum\Discussion\Discussion;
use Flarum\Foundation\IconImage\HasIconImage;
use Flarum\Group\Permission;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string $description
 * @property string $color
 * @property bool $is_primary
 * @property int|null $position
 * @property int|null $parent_id
 * @property string|null $default_sort
 * @property bool $is_restricted
 * @property bool $is_hidden
 * @property int $discussion_count
 * @property \Carbon\Carbon $last_posted_at
 * @property int $last_posted_discussion_id
 * @property int $last_posted_user_id
 * @property string $icon
 * @property string|null $icon_image_path
 * @property int $icon_image_scales
 * @property-read string|null $icon_image_url
 * @property-read string|null $icon_image_srcset
 *
 * @property TagState|null $state
 * @property Tag|null $parent
 * @property-read Collection<int, Tag> $children
 * @property-read Collection<int, Discussion> $discussions
 * @property Discussion|null $lastPostedDiscussion
 * @property User|null $lastPostedUser
 */
class Tag extends AbstractModel
{
    use ScopeVisibilityTrait;
    use HasFactory;
    use HasIconImage;

    protected $table = 'tags';

    protected $casts = [
        'is_hidden' => 'bool',
        'is_restricted' => 'bool',
        'is_primary' => 'bool',
        'last_posted_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public static function boot()
    {
        parent::boot();

        static::saved(function (self $tag) {
            if ($tag->wasUnrestricted()) {
                $tag->deletePermissions();
            }
        });

        static::creating(function (self $tag) {
            if ($tag->is_primary) {
                $tag->position = static::query()
                    ->when($tag->parent_id, fn ($query) => $query->where('parent_id', $tag->parent_id))
                    ->where('is_primary', true)
                    ->max('position') + 1;
            }
        });

        static::deleted(function (self $tag) {
            $tag->deletePermissions();
        });
    }

    public static function build(?string $name, ?string $slug, ?string $description, ?string $color, ?string $icon, ?bool $isHidden): static
    {
        $tag = new static;

        $tag->name = $name;
        $tag->slug = $slug;
        $tag->description = $description;
        $tag->color = $color;
        $tag->icon = $icon;
        $tag->is_hidden = (bool) $isHidden;

        return $tag;
    }

    /**
     * Whether this is a primary tag: a top-level primary tag, or a child of one.
     *
     * Use this rather than checking `position`. Secondary tags have no position
     * in 2.x, but that is an implementation detail which may change.
     */
    public function isPrimary(): bool
    {
        return (bool) $this->is_primary;
    }

    /**
     * Whether this is a secondary tag.
     */
    public function isSecondary(): bool
    {
        return ! $this->isPrimary();
    }

    /**
     * Whether this is a child of a primary tag.
     */
    public function isChild(): bool
    {
        return $this->parent_id !== null;
    }

    /**
     * Whether this is a primary tag without a parent.
     */
    public function isPrimaryParent(): bool
    {
        return $this->isPrimary() && ! $this->isChild();
    }

    /**
     * Limit the query to primary tags, children of primary tags included.
     */
    public function scopePrimary(Builder $query): Builder
    {
        return $query->where('is_primary', true);
    }

    /**
     * Limit the query to secondary tags.
     */
    public function scopeSecondary(Builder $query): Builder
    {
        return $query->where('is_primary', false);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class);
    }

    /**
     * @return HasMany<self, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function lastPostedDiscussion(): BelongsTo
    {
        return $this->belongsTo(Discussion::class, 'last_posted_discussion_id');
    }

    public function lastPostedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_posted_user_id');
    }

    /**
     * @return BelongsToMany<Discussion, $this>
     */
    public function discussions(): BelongsToMany
    {
        return $this->belongsToMany(Discussion::class);
    }

    public function refreshLastPostedDiscussion(): static
    {
        if ($lastPostedDiscussion = $this->discussions()->where('is_private', false)->whereNull('hidden_at')->latest('last_posted_at')->first()) {
            $this->setLastPostedDiscussion($lastPostedDiscussion);
        } else {
            $this->setLastPostedDiscussion(null);
        }

        return $this;
    }

    public function setLastPostedDiscussion(?Discussion $discussion = null): static
    {
        $this->last_posted_at = optional($discussion)->last_posted_at;
        $this->last_posted_discussion_id = optional($discussion)->id;
        $this->last_posted_user_id = optional($discussion)->last_posted_user_id;

        return $this;
    }

    /**
     * @return HasOne<TagState, $this>
     */
    public function state(): HasOne
    {
        return $this->hasOne(TagState::class);
    }

    /**
     * Get the state model for a user, or instantiate a new one if it does not
     * exist.
     */
    public function stateFor(User $user): TagState
    {
        // Use the loaded state if the relation is loaded, and either:
        // 1. The state is null, or
        // 2. The state belongs to the given user.
        // This ensures that if a non-null state is loaded, it belongs to the correct user.
        // If these conditions are not met, we query the database for the user's state.
        if ($this->relationLoaded('state') && (! $this->state || $this->state->user_id === $user->id)) {
            $state = $this->state;
        } else {
            $state = $this->state()->where('user_id', $user->id)->first();
        }

        if (! $state) {
            $state = new TagState;
            $state->tag_id = $this->id;
            $state->user_id = $user->id;
        }

        return $state;
    }

    public function scopeWithStateFor(Builder $query, User $user): Builder
    {
        return $query->with([
            'state' => function ($query) use ($user) {
                $query->where('user_id', $user->id);
            }
        ]);
    }

    /**
     * Has this tag been unrestricted recently?
     */
    public function wasUnrestricted(): bool
    {
        return ! $this->is_restricted && $this->wasChanged('is_restricted');
    }

    /**
     * Delete all permissions belonging to this tag.
     */
    public function deletePermissions(): void
    {
        Permission::where('permission', 'like', "tag{$this->id}.%")->delete();
    }

    /**
     * Build a subquery that selects the IDs of tags the user has the given
     * permission on. Used inline by scopeWhereHasPermission so the DB does
     * the filtering — avoids fetching every tag into PHP per call.
     */
    protected static function buildPermissionSubquery(QueryBuilder $base, bool $isAdmin, bool $hasGlobalPermission, iterable $tagIdsWithPermission): void
    {
        $base
            ->from('tags as perm_tags')
            ->select('perm_tags.id');

        // Admins have all permissions in all tags by default; no need to
        // narrow the subquery.
        if ($isAdmin) {
            return;
        }

        $base->where(function ($query) use ($tagIdsWithPermission) {
            $query
                ->where('perm_tags.is_restricted', true)
                ->whereIn('perm_tags.id', $tagIdsWithPermission);
        });

        if ($hasGlobalPermission) {
            $base->orWhere('perm_tags.is_restricted', false);
        }
    }

    /**
     * The IDs of the tags the user has been granted the permission in, by name.
     * Neither global permissions nor admins are considered.
     *
     * A tag permission is stored as `tag{id}.{permission}`. Discussion
     * abilities are asked for by name (`hide`) and stored with their
     * prefix (`discussion.hide`), so accept either, but only exactly:
     * `discussion.hidePosts` is not `discussion.hide`.
     *
     * @internal
     * @return int[]
     */
    public static function idsGrantedTo(User $user, string $permission): array
    {
        return collect($user->getPermissions())
            ->map(fn (string $p) => preg_match('/^tag(\d+)\.(.+)$/', $p, $matches) ? $matches : null)
            ->filter(fn (?array $matches) => $matches && in_array($matches[2], [$permission, "discussion.$permission"], true))
            ->map(fn (array $matches) => (int) $matches[1])
            ->values()
            ->all();
    }

    /**
     * A tag qualifies when the user has the permission in it and in its
     * parent. With `$openParents`, an unrestricted parent qualifies as well,
     * for callers that, like the tags DiscussionPolicy, only look at
     * restricted tags.
     *
     * @param int[]|null $grantedTagIds @internal The result of `idsGrantedTo()` for the same user and permission. Not checked.
     */
    public function scopeWhereHasPermission(Builder $query, User $user, string $currPermission, bool $openParents = false, ?array $grantedTagIds = null): Builder
    {
        $hasGlobalPermission = $user->hasPermission($currPermission) || $user->hasPermission("discussion.$currPermission");
        $isAdmin = $user->isAdmin();

        $tagIdsWithPermission = $grantedTagIds ?? static::idsGrantedTo($user, $currPermission);

        return $query
            ->where(function ($query) use ($isAdmin, $hasGlobalPermission, $tagIdsWithPermission, $openParents) {
                $query
                    ->whereIn('tags.id', function ($query) use ($isAdmin, $hasGlobalPermission, $tagIdsWithPermission) {
                        static::buildPermissionSubquery($query, $isAdmin, $hasGlobalPermission, $tagIdsWithPermission);
                    })
                    ->where(
                        fn ($query) => $query
                            ->whereIn('tags.parent_id', function ($query) use ($isAdmin, $hasGlobalPermission, $tagIdsWithPermission) {
                                static::buildPermissionSubquery($query, $isAdmin, $hasGlobalPermission, $tagIdsWithPermission);
                            })
                            ->orWhereNull('tags.parent_id')
                            ->when($openParents, fn ($query) => $query->orWhereIn('tags.parent_id', function ($query) {
                                $query->select('open_parents.id')->from('tags as open_parents')->where('open_parents.is_restricted', false);
                            }))
                    );
            });
    }
}
