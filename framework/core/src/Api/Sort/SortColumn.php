<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Sort;

use Illuminate\Support\Str;
use Tobyz\JsonApiServer\Context;
use Tobyz\JsonApiServer\Laravel\Sort\SortColumn as BaseSortColumn;

class SortColumn extends BaseSortColumn
{
    protected array $alias = [
        'asc' => null,
        'desc' => null,
    ];

    protected bool $nullsLowest = false;

    /**
     * Order nulls below every value on PostgreSQL too, as the other databases do.
     *
     * PostgreSQL can't answer this order from a plain index on the column.
     */
    public function nullsLowest(bool $nullsLowest = true): static
    {
        $this->nullsLowest = $nullsLowest;

        return $this;
    }

    public function apply(object $query, string $direction, Context $context): void
    {
        if ($this->nullsLowest && $query->getConnection()->getDriverName() === 'pgsql') {
            $column = $query->getGrammar()->wrap($this->column ?: Str::snake($this->name));

            $query->orderByRaw("$column is null ".($direction === 'desc' ? 'asc' : 'desc'));
        }

        parent::apply($query, $direction, $context);
    }

    public function ascendingAlias(?string $alias): static
    {
        $this->alias['asc'] = $alias;

        return $this;
    }

    public function descendingAlias(?string $alias): static
    {
        $this->alias['desc'] = $alias;

        return $this;
    }

    public function sortMap(): array
    {
        $map = [];

        foreach ($this->alias as $direction => $alias) {
            if ($alias) {
                $sort = ($direction === 'asc' ? '' : '-').$this->name;
                $map[$alias] = $sort;
            }
        }

        return $map;
    }
}
