<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Post\Filter;

use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchState;
use Flarum\Search\ValidateFilterTrait;
use Illuminate\Database\Eloquent\Builder;

/**
 * Posts by how they were made: `source:api`, `source:mcp,api`, `-source:mcp`.
 *
 * @implements FilterInterface<DatabaseSearchState>
 */
class SourceFilter implements FilterInterface
{
    use ValidateFilterTrait;

    public function getFilterKey(): string
    {
        return 'source';
    }

    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
        // Filtering on sources would reveal them to those who can't view them.
        if (! $state->getActor()->can('viewPostSource')) {
            return;
        }

        // Keys are lowercase; lowering the input keeps matching the same on every database.
        $sources = array_values(array_filter(
            array_map(fn (string $source): string => strtolower(trim($source)), $this->asStringArray($value)),
            fn (string $source): bool => $source !== ''
        ));

        if (! $negate) {
            $state->getQuery()->whereIn('posts.created_via', $sources);

            return;
        }

        // NOT IN never matches NULL, which is every post made in the forum itself.
        $state->getQuery()->where(function (Builder $query) use ($sources): void {
            $query->whereNull('posts.created_via')->orWhereNotIn('posts.created_via', $sources);
        });
    }
}
