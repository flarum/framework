<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\PHPStan\Tests\Fixtures\MissingHelpers;

use Illuminate\Contracts\View\Factory;
use Illuminate\Support\Facades\Date;

// Larastan's own handling of these calls view() and now().
function checkLarastanHelpers(Factory $view): mixed
{
    return [$view->make('fixture::missing'), Date::now()];
}

// Whether a view exists is only known at runtime, so both outcomes stay possible.
function checkViewExists(Factory $view): string
{
    if ($view->exists('fixture::optional')) {
        return 'optional';
    }

    return 'default';
}

/**
 * @param Factory $documented
 */
function checkViewExistsWithoutNativeType($documented): bool
{
    return $documented->exists('fixture::optional') || resolve(Factory::class)->exists('fixture::other');
}

function checkMissingView(Factory $view): void
{
    $name = 'fixture::optional';

    if (! $view->exists($name)) {
        expectsInt($name);
    }
}

function expectsInt(int $value): void
{
}

function checkMissingHelpers(): mixed
{
    return [view('fixture::missing', []), now('UTC'), \database_path('fixture')];
}

function checkMissingHelperCallables(): mixed
{
    return [view(...), now(...), \database_path(...)];
}

function checkGuardedHelpers(): mixed
{
    return [
        function_exists('view') ? view('fixture::missing', [], []) : null,
        function_exists('now') ? now('UTC') : null,
        function_exists('now') ? now(...) : null,
    ];
}

function database_path(): string
{
    return '';
}

function checkOwnFunction(): string
{
    return database_path();
}
