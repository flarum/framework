<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\PHPStan\Tests\Fixtures\ClassModelCast;

use Flarum\Extend;
use Flarum\User\User;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Casts\AsArrayObject;
use Illuminate\Database\Eloquent\Model;

/**
 * @implements CastsAttributes<string, int|string|null>
 */
class HistoryCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): string
    {
        return (string) $value;
    }

    /**
     * @param int|string|null $value
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : (string) $value;
    }
}

enum Status: string
{
    case Open = 'open';
}

enum Priority
{
    case Low;
}

return [
    (new Extend\Model(User::class))
        ->cast('class_cast', HistoryCast::class)
        ->cast('quoted_class_cast', 'Flarum\PHPStan\Tests\Fixtures\ClassModelCast\HistoryCast')
        ->cast('castable_class_cast', AsArrayObject::class)
        ->cast('expression_cast', HistoryCast::class.':argument')
        ->cast('quoted_class_with_argument_cast', 'Flarum\PHPStan\Tests\Fixtures\ClassModelCast\HistoryCast:argument')
        ->cast('enum_cast', Status::class)
        ->cast('unit_enum_cast', Priority::class)
        ->cast('decimal_cast', 'decimal:2')
        ->cast('date_cast', 'datetime')
        ->cast('formatted_date_cast', 'datetime:Y-m-d')
        ->cast('immutable_date_cast', 'immutable_datetime')
        ->cast('timestamp_cast', 'timestamp')
        ->cast('encrypted_array_cast', 'encrypted:array')
        ->cast('unknown_cast', 'Flarum\PHPStan\Tests\Fixtures\ClassModelCast\MissingCast')
        ->cast('non_literal_name_'.'cast', 'integer'),
];
