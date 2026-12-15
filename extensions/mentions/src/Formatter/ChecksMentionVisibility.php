<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Formatter;

use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use WeakMap;

trait ChecksMentionVisibility
{
    /**
     * Static because a formatter is constructed for every render.
     *
     * @var WeakMap<User, array<true>>|null
     */
    private static ?WeakMap $hiddenIds = null;

    /**
     * Whether the model exists but the actor cannot see it.
     *
     * Relations loaded before rendering are not always scoped to the actor, so
     * finding a mentioned model in one does not mean it may be shown.
     *
     * @param Builder $query the models to check, not scoped to the actor; only used on the actor's first call
     */
    private function isHiddenFrom(User $actor, int $id, Builder $query): bool
    {
        self::$hiddenIds ??= new WeakMap();

        self::$hiddenIds[$actor] ??= array_fill_keys(
            $query
                ->whereNotIn('id', $query->getModel()->newQuery()->whereVisibleTo($actor)->select('id'))
                ->pluck('id')
                ->all(),
            true
        );

        return isset(self::$hiddenIds[$actor][$id]);
    }
}
