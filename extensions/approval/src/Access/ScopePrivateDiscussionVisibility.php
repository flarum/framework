<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Approval\Access;

use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

class ScopePrivateDiscussionVisibility
{
    public function __invoke(User $actor, Builder $query): void
    {
        // Wrapped in an orWhere: this adds a subset of private discussions that
        // become visible, it does not restrict the visible set.
        $query->orWhere(function ($query) use ($actor): void {
            $query->where('discussions.is_approved', 0)
                ->where(function (Builder $query) use ($actor): void {
                    $query->where('discussions.user_id', $actor->id)
                        ->orWhere(fn (Builder $query) => WhereCanApprovePosts::apply($actor, $query));
                });
        });
    }
}
