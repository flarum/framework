<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User\Search;

use Flarum\Search\AbstractFulltextFilter;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\SearchState;
use Illuminate\Database\Eloquent\Builder;

/**
 * @extends AbstractFulltextFilter<DatabaseSearchState>
 */
class FulltextFilter extends AbstractFulltextFilter
{
    /**
     * Matches the text anywhere in a username, so part of a name finds them,
     * with usernames that start with it first.
     */
    public function search(SearchState $state, string $value): void
    {
        $value = addcslashes($value, '\\%_');

        $state->getQuery()->whereLike('users.username', "%$value%");

        $state->setDefaultSort(function (Builder $query) use ($value): void {
            $startsWith = $query->getQuery()->newQuery()->whereLike('users.username', "$value%");

            $query
                ->orderByRaw('CASE WHEN '.substr($query->getGrammar()->compileWheres($startsWith), 6).' THEN 0 ELSE 1 END', $startsWith->getBindings())
                ->orderBy('users.username');
        });
    }
}
