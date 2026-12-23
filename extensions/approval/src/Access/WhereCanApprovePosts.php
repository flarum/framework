<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Approval\Access;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The `1 = 1` / `1 != 1` seed decides alone when no scoper is registered, as Laravel drops an empty nested where group.
 * In the tags ability scope only restricted tags count, so an open child is ignored. A restricted child counts and
 * fails when its restricted parent does not grant `approvePosts`; the tags DiscussionPolicy checks the tag alone.
 */
class WhereCanApprovePosts
{
    /**
     * @param Builder<Discussion> $query
     */
    public static function apply(User $actor, Builder $query): void
    {
        $approvePostsScopes = function ($query) use ($actor): void {
            $query->whereVisibleTo($actor, 'approvePosts');
        };

        if ($actor->hasPermission('discussion.approvePosts')) {
            $query->whereRaw('1 = 1')->where($approvePostsScopes);
        } else {
            $query->whereRaw('1 != 1')->orWhere($approvePostsScopes);
        }
    }
}
