<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User\Search\Filter;

use Flarum\Group\Group;
use Flarum\Group\ResolvesGroupIdentifiers;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Filter\DescribesFilter;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchState;
use Flarum\Search\ValidateFilterTrait;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * @implements FilterInterface<DatabaseSearchState>
 */
class GroupFilter implements FilterInterface, DescribesFilter
{
    use ResolvesGroupIdentifiers;
    use ValidateFilterTrait;

    public function getFilterKey(): string
    {
        return 'group';
    }

    public function describe(User $actor): ?array
    {
        return ['kind' => 'relationship', 'related' => 'groups', 'negatable' => true];
    }

    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
        $this->constrain($state->getQuery(), $state->getActor(), $value, $negate);
    }

    protected function constrain(Builder $query, User $actor, string|array $rawQuery, bool $negate): void
    {
        $groupIds = $this->groupIds($actor, $this->asStringArray($rawQuery));

        // Every user is a member, though none is listed in group_user.
        if (in_array(Group::MEMBER_ID, $groupIds, true)) {
            if ($negate) {
                $query->whereRaw('0 = 1');
            }

            return;
        }

        $members = fn (QueryBuilder $members) => $members->selectRaw('1')
            ->from('group_user')
            ->whereColumn('group_user.user_id', 'users.id')
            ->whereIn('group_user.group_id', $groupIds);

        // NOT EXISTS rather than NOT IN: PostgreSQL plans only the former as an anti-join.
        $query->whereExists($members, 'and', $negate);
    }
}
