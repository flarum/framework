<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Search\Database;

use Closure;
use Flarum\Search\SearchState;
use Illuminate\Database\Eloquent\Builder;

class DatabaseSearchState extends SearchState
{
    protected Builder $query;

    /**
     * @var array<string, Closure(Builder, string): void>
     */
    protected array $sortAppliers = [];

    public function setQuery(Builder $query): void
    {
        $this->query = $query;
    }

    public function getQuery(): Builder
    {
        return $this->query;
    }

    /**
     * @param array<string, Closure(Builder, string): void> $sortAppliers
     */
    public function setSortAppliers(array $sortAppliers): void
    {
        $this->sortAppliers = $sortAppliers;
    }

    /**
     * @return array<string, Closure(Builder, string): void>
     */
    public function getSortAppliers(): array
    {
        return $this->sortAppliers;
    }
}
