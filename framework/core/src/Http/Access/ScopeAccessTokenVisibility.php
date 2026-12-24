<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http\Access;

use Flarum\Group\Group;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class ScopeAccessTokenVisibility
{
    public function __invoke(User $actor, Builder $query): void
    {
        if ($actor->isGuest()) {
            $query->whereRaw('FALSE');
        } elseif (! $actor->hasPermission('moderateAccessTokens')) {
            $query->where('user_id', $actor->id);
        } elseif (! $actor->isAdmin()) {
            $query->whereNotIn('user_id', fn (QueryBuilder $query) => $query
                ->select('user_id')
                ->from('group_user')
                ->where('group_id', Group::ADMINISTRATOR_ID));
        }
    }
}
