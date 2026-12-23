<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\PHPStan\Tests\Fixtures\ClassModelCast;

use Flarum\User\User;

function expectsInt(int $value): void
{
}

function expectsString(string $value): void
{
}

function checkClassCasts(User $user): void
{
    expectsInt($user->class_cast);
    expectsInt($user->quoted_class_cast);
    expectsInt($user->quoted_class_with_argument_cast);
    expectsInt($user->enum_cast);
    expectsInt($user->unit_enum_cast);
    expectsInt($user->decimal_cast);
    expectsInt($user->date_cast);
    expectsInt($user->formatted_date_cast);
    expectsInt($user->immutable_date_cast);
    expectsString($user->timestamp_cast);
    expectsInt($user->encrypted_array_cast);

    // set() accepts more than get() returns.
    $user->class_cast = 5;
    $user->enum_cast = 'open';
    $user->unit_enum_cast = 'Low';
    $user->decimal_cast = 1.5;

    // Writes the cast can't take are reported.
    $user->class_cast = new \stdClass();
    $user->enum_cast = 5;

    // None of these can be read statically, so anything goes.
    $user->castable_class_cast = new \stdClass();
    $user->expression_cast = new \stdClass();
    $user->unknown_cast = new \stdClass();
}
