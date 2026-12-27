<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Discussion\Access;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The query counterpart of `$actor->can($ability, $discussion)`. The global
 * permission is only the default: the ability's visibility scopers apply to
 * its holders too, as an extension's policy may deny them.
 *
 * Scopers add access with `orWhere`. For holders, admins included, a `where`
 * denies, unless a scoper that ran before it added access.
 *
 * @internal
 */
class WhereActorCan
{
    /**
     * @param Builder<Discussion> $query
     */
    public static function apply(User $actor, Builder $query, string $ability): void
    {
        if ($actor->hasPermission('discussion.'.$ability)) {
            // Not nested, so that a scoper adding access with `orWhere` can't
            // narrow what the global permission gives.
            $query->whereRaw('1 = 1')->whereVisibleTo($actor, $ability);

            return;
        }

        // Laravel drops an empty nested where, so without scopers this
        // matches nothing.
        $query->whereRaw('1 != 1')->orWhere(function (Builder $query) use ($actor, $ability): void {
            $query->whereVisibleTo($actor, $ability);
        });
    }
}
