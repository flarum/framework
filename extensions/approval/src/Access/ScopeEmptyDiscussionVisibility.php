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
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Reads the posts' columns instead of nesting their visibility scopes, which nest discussion scopes again and overflow
 * the parser stack of SQLite before 3.46.1.
 *
 * @see https://github.com/flarum/framework/issues/5650
 */
class ScopeEmptyDiscussionVisibility
{
    public function __invoke(User $actor, Builder $query): void
    {
        $query->orWhere(function ($query) use ($actor) {
            $pendingComment = function (QueryBuilder $query) {
                $query->selectRaw('1')
                    ->from('posts')
                    ->whereColumn('posts.discussion_id', 'discussions.id')
                    ->where('posts.type', 'comment')
                    ->where('posts.is_approved', false)
                    ->whereNull('posts.hidden_at');
            };

            $query->where('discussions.is_private', true)
                ->whereExists($pendingComment);

            if (! $actor->hasPermission('discussion.approvePosts')) {
                $query->where(function ($query) use ($actor, $pendingComment) {
                    $query->whereExists(function ($query) use ($actor, $pendingComment) {
                        $pendingComment($query);
                        $query->where('posts.user_id', $actor->id);
                    })->orWhere(function ($query) use ($actor) {
                        $query->whereVisibleTo($actor, 'approvePosts');
                    });
                });
            }
        });
    }
}
