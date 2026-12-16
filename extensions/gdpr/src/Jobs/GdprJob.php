<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Jobs;

use Flarum\Queue\AbstractJob;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

abstract class GdprJob extends AbstractJob
{
    /**
     * Applies to the next transaction only, so call it right before that starts:
     * any query in between uses it up.
     */
    protected function useReadCommitted(ConnectionInterface $connection): void
    {
        if ($connection instanceof Connection
            && $connection->transactionLevel() === 0
            && in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)
        ) {
            $connection->unprepared('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }
}
