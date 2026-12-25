<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Search\Filter;

use Flarum\User\User;

/**
 * Lets a filter describe itself to the generic admin tables.
 */
interface DescribesFilter
{
    /**
     * Return null to hide the filter from an actor for whom `filter()` ignores the value.
     *
     * - `label`: translation key or literal; defaults to the same-named field's
     *   label, else `core.admin.resource.{type}.filters.{snake_key}`;
     * - `schema`: a JSON Schema fragment of one value (`['type' => 'string', 'format' => 'date']`);
     * - `enumLabels`: value => translation key or literal;
     * - `related`: the resource type of a `relationship` filter;
     * - `multiple`: the value is a comma separated list;
     * - `range`: the value is `from..to`, either side may be empty (see `FiltersByRange`);
     * - `required`: always applied; `default`: the value when none is given;
     * - `negatable`: `-key` negates the filter.
     *
     * @return array{kind: 'string'|'boolean'|'enum'|'relationship'|'date'|'number', label?: string, schema?: array<string, mixed>, enum?: list<string>, enumLabels?: array<string, string>, related?: string, multiple?: bool, range?: bool, required?: bool, default?: string, negatable?: bool}|null
     */
    public function describe(User $actor): ?array;
}
