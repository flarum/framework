<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Database;

use Illuminate\Database\ConcurrencyErrorDetector;
use Throwable;

/**
 * Transient database errors that may succeed on a fresh transaction attempt.
 */
class TransientDatabaseErrors
{
    /**
     * How many times a write transaction may be attempted before it is surfaced.
     */
    public const TRANSACTION_ATTEMPTS = 3;

    public static function causedBy(Throwable $throwable): bool
    {
        return (new ConcurrencyErrorDetector)->causedByConcurrencyError($throwable);
    }
}