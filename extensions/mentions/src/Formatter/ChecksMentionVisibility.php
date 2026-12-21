<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Formatter;

use Flarum\Group\Group;
use Flarum\Group\PermissionCache;
use Flarum\User\Guest;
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
     * @param User|null $actor null for a render without an actor, which is checked as a guest
     * @param Builder $query the models to check, not scoped to the actor; only used on the actor's first call
     */
    private function isHiddenFrom(?User $actor, int $id, Builder $query): bool
    {
        if (! $actor) {
            // Kept with the guest group's permissions, so it is forgotten when they change and as each queued job starts.
            $hidden = resolve(PermissionCache::class)->remember(
                [Group::GUEST_ID],
                static::class.'::hiddenIds',
                fn () => $this->hiddenIds(new Guest(), $query)
            );

            return isset($hidden[$id]);
        }

        self::$hiddenIds ??= new WeakMap();
        self::$hiddenIds[$actor] ??= $this->hiddenIds($actor, $query);

        return isset(self::$hiddenIds[$actor][$id]);
    }

    /**
     * @return array<true>
     */
    private function hiddenIds(User $actor, Builder $query): array
    {
        return array_fill_keys(
            $query
                ->whereNotIn('id', $query->getModel()->newQuery()->whereVisibleTo($actor)->select('id'))
                ->pluck('id')
                ->all(),
            true
        );
    }
}
