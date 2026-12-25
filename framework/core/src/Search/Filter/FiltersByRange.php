<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Search\Filter;

use Carbon\Carbon;
use Flarum\Foundation\ValidationException as FlarumValidationException;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filters a column by a `from..to` value (see `RangeValue`), both ends included.
 * A negated range also matches rows where the column is null.
 */
trait FiltersByRange
{
    /**
     * @param 'date'|'number' $kind
     */
    protected function constrainRange(Builder $query, string $column, string|array $value, bool $negate, string $kind = 'date'): void
    {
        $range = is_array($value) ? null : RangeValue::parse(trim($value, '"'), $kind);

        if ($range === null) {
            throw new FlarumValidationException([
                'message' => resolve(TranslatorInterface::class)->trans('core.api.invalid_filter_type.must_be_range_message', ['{filter}' => $this->getFilterKey()]),
            ]);
        }

        [$from, $to] = $range;

        $constrain = function (Builder $query) use ($column, $from, $to, $kind) {
            if ($from !== null) {
                $query->where($column, '>=', $kind === 'date' ? "$from 00:00:00" : (float) $from);
            }

            if ($to !== null) {
                $kind === 'date'
                    ? $query->where($column, '<', Carbon::parse($to)->addDay()->format('Y-m-d 00:00:00'))
                    : $query->where($column, '<=', (float) $to);
            }
        };

        if ($negate) {
            $query->where(fn (Builder $query) => $query->whereNot($constrain)->orWhereNull($column));
        } else {
            $query->where($constrain);
        }
    }

    /**
     * @param 'date'|'number' $kind
     *
     * @return array{kind: 'date'|'number', range: true, negatable: true, schema: array<string, string>}
     */
    protected function describeRange(string $kind = 'date'): array
    {
        return [
            'kind' => $kind,
            'range' => true,
            'negatable' => true,
            'schema' => $kind === 'date' ? ['type' => 'string', 'format' => 'date'] : ['type' => 'number'],
        ];
    }
}
