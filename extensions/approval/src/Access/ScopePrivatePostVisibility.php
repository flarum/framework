<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Approval\Access;

use Closure;
use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

class ScopePrivatePostVisibility
{
    public function __invoke(User $actor, Builder $query): void
    {
        // Wrapped in an orWhere: this adds a subset of private posts that become
        // visible, it does not restrict the visible set.
        $query->orWhere(function ($query) use ($actor): void {
            $query->where('posts.is_approved', 0)
                ->where(function (Builder $query) use ($actor): void {
                    $query->where('posts.user_id', $actor->id)
                        ->orWhereExists($this->discussionWhereCanApprovePosts($actor));
                });
        });
    }

    private function discussionWhereCanApprovePosts(User $actor): Closure
    {
        return function ($query) use ($actor): void {
            $query->selectRaw('1')
                ->from('discussions')
                ->whereColumn('discussions.id', 'posts.discussion_id')
                ->where(fn ($query) => WhereCanApprovePosts::apply($actor, Discussion::query()->setQuery($query)));
        };
    }
}
