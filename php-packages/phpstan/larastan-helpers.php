<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

// Larastan calls these laravel/framework helpers itself, and Flarum doesn't have
// them. They exist only during the analysis: MissingHelperRule reports analysed code
// that uses a function declared in this file.

use Illuminate\Support\Carbon;

if (! function_exists('database_path')) {
    function database_path($path = ''): string
    {
        return __DIR__."/../../$path";
    }
}

if (! function_exists('now')) {
    function now($tz = null): Carbon
    {
        return Carbon::now($tz);
    }
}

if (! function_exists('view')) {
    function view($view = null, $data = [], $mergeData = [])
    {
        // The analysed site can't tell which views exist: the installer's and those of
        // extensions that aren't enabled have no namespace registered in it.
        return new class {
            public function exists(string $view): bool
            {
                return true;
            }
        };
    }
}
