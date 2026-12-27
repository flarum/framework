<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Discussion\Access;

use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

class ScopeDiscussionVisibility
{
    public function __invoke(User $actor, Builder $query): void
    {
        if ($actor->cannot('viewForum')) {
            $query->whereRaw('FALSE');

            return;
        }

        // Hide private discussions by default.
        $query->where(function ($query) use ($actor): void {
            $query->where('discussions.is_private', false)
            ->orWhere(function ($query) use ($actor): void {
                $query->whereVisibleTo($actor, 'viewPrivate');
            });
        });

        // Hide hidden discussions, unless they are authored by the current
        // user, or the current user has permission to view hidden discussions.
        $query->where(function ($query) use ($actor): void {
            $query->whereNull('discussions.hidden_at')
                ->orWhere('discussions.user_id', $actor->id)
                ->orWhere(function ($query) use ($actor): void {
                    WhereActorCan::apply($actor, $query, 'hide');
                });
        });

        // Hide discussions with no comments, unless they are authored by the
        // current user, or the user is allowed to edit the discussion's posts.
        // comment_count leaves out private comments, so `viewEmpty` lets
        // extensions show a discussion whose comments are all private.
        $query->where(function ($query) use ($actor): void {
            $query->where('discussions.comment_count', '>', 0)
                ->orWhere('discussions.user_id', $actor->id)
                ->orWhere(function ($query) use ($actor): void {
                    WhereActorCan::apply($actor, $query, 'editPosts');
                })
                ->orWhere(function ($query) use ($actor): void {
                    $query->whereVisibleTo($actor, 'viewEmpty');
                });
        });
    }
}
