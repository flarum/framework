<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Access;

use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class ScopeDiscussionVisibilityForAbility
{
    public function __invoke(User $actor, Builder $query, string $ability): void
    {
        // Automatic scoping should be applied to the global `view` ability,
        // and to arbitrary abilities that aren't subqueries of `view`.
        // For example, if we want to scope discussions where the user can
        // edit posts, this should apply.
        // But if we are expanding a restriction of `view` (for example,
        // `viewPrivate`), we shouldn't apply this query again.
        if (Str::startsWith($ability, 'view') && $ability !== 'view') {
            return;
        }

        // Avoid an infinite recursive loop.
        if (Str::endsWith($ability, 'InRestrictedTags')) {
            return;
        }

        // Admins have every permission in every tag. Not left empty: Laravel
        // drops an empty nested where, which a caller's `1 = 0 or (...)` needs.
        if ($ability !== 'view' && $actor->isAdmin()) {
            $query->whereRaw('1 = 1');

            return;
        }

        // `view` is a special case where the permission string is represented by `viewForum`.
        $permission = $ability === 'view' ? 'viewForum' : $ability;

        $hasGlobalPermission = $actor->hasPermission($permission) || $actor->hasPermission("discussion.$permission");

        // An ability other than `view` counts only restricted tags, so an open
        // child is ignored. A restricted child counts and fails when its restricted
        // parent does not grant the ability; the tags DiscussionPolicy checks the
        // tag alone.
        $onlyRestrictedTags = $ability !== 'view';
        $requiresPermittedTag = $onlyRestrictedTags && ! $hasGlobalPermission;

        $grantedTagIds = Tag::idsGrantedTo($actor, $permission);

        // Most actors have a moderation ability in no tag at all, and this scope
        // runs many times per request: don't build subqueries that match nothing.
        $noPermittedTag = $requiresPermittedTag && $grantedTagIds === [];

        $permittedTagIds = function ($query) use ($actor, $permission, $requiresPermittedTag, $grantedTagIds): void {
            Tag::query()->setQuery($query->from('tags'))->whereHasPermission($actor, $permission, $requiresPermittedTag, $grantedTagIds)->select('tags.id');
        };

        // Exclude discussions with a counted tag that doesn't grant the
        // permission: a double notIn, because every such tag must grant it,
        // not just one.
        $query->where(function ($query) use ($actor, $permission, $onlyRestrictedTags, $requiresPermittedTag, $noPermittedTag, $permittedTagIds): void {
            $query
                ->where(function ($query) use ($onlyRestrictedTags, $requiresPermittedTag, $noPermittedTag, $permittedTagIds): void {
                    if ($noPermittedTag) {
                        $query->whereRaw('1 = 0');

                        return;
                    }

                    $query->whereNotIn('discussions.id', function ($query) use ($onlyRestrictedTags, $permittedTagIds): void {
                        $query->select('discussion_id')
                            ->from('discussion_tag')
                            ->whereNotIn('tag_id', $permittedTagIds)
                            ->when($onlyRestrictedTags, fn ($query) => $query->whereIn('tag_id', function ($query): void {
                                $query->select('id')->from('tags')->where('is_restricted', true);
                            }));
                    });

                    if ($requiresPermittedTag) {
                        $query->whereIn('discussions.id', function ($query) use ($permittedTagIds): void {
                            $query->select('discussion_id')
                                ->from('discussion_tag')
                                ->whereIn('tag_id', $permittedTagIds);
                        });
                    }
                })
                ->orWhere(function ($query) use ($actor, $permission): void {
                    // Allow extensions a way to override scoping for any given permission.
                    $query->whereVisibleTo($actor, "{$permission}InRestrictedTags");
                });
        });

        // Hide discussions with no tags if the user doesn't have that global
        // permission.
        if (! $hasGlobalPermission) {
            $query->has('tags');
        }
    }
}
