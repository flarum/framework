<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Group;

use Flarum\User\User;

trait ResolvesGroupIdentifiers
{
    /**
     * The IDs of the groups visible to the actor that the identifiers name, by
     * ID or by singular or plural name in any case.
     *
     * @param string[] $identifiers
     * @return int[]
     */
    protected function groupIds(User $actor, array $identifiers): array
    {
        $ids = [];
        $names = [];

        foreach ($identifiers as $identifier) {
            if (ctype_digit(trim($identifier))) {
                $ids[] = (int) $identifier;
            } else {
                $names[] = $this->normalizeGroupName($identifier);
            }
        }

        // Names are compared here rather than in SQL, where case folding and
        // collation differ between databases. There are only ever a handful of groups.
        return Group::whereVisibleTo($actor)
            ->get()
            ->filter(fn (Group $group): bool => in_array($group->id, $ids, true)
                || in_array($this->normalizeGroupName($group->name_singular), $names, true)
                || in_array($this->normalizeGroupName($group->name_plural), $names, true))
            ->map(fn (Group $group) => $group->id)
            ->values()
            ->all();
    }

    protected function normalizeGroupName(string $name): string
    {
        return mb_convert_case(trim($name), MB_CASE_FOLD);
    }
}
