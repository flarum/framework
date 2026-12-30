<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Database;

use Flarum\Database\TransientDatabaseErrors;
use Flarum\Testing\unit\TestCase;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\Test;

class TransientDatabaseErrorsTest extends TestCase
{
    #[Test]
    public function it_treats_mariadb_error_1020_as_transient(): void
    {
        $previous = new \Exception(
            'SQLSTATE[HY000]: General error: 1020 Record has changed since last read in table \'discussion_tag\'; try restarting transaction'
        );

        $exception = new QueryException(
            'flarum',
            'insert into `discussion_tag` (`discussion_id`, `tag_id`) values (?, ?)',
            [1, 1],
            $previous
        );

        $this->assertTrue(TransientDatabaseErrors::causedBy($exception));
    }

    #[Test]
    public function it_treats_deadlocks_as_transient(): void
    {
        $previous = new \Exception('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');

        $exception = new QueryException('flarum', 'update', [], $previous);

        $this->assertTrue(TransientDatabaseErrors::causedBy($exception));
    }

    #[Test]
    public function it_does_not_treat_unrelated_errors_as_transient(): void
    {
        $previous = new \Exception('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry');

        $exception = new QueryException('flarum', 'insert', [], $previous);

        $this->assertFalse(TransientDatabaseErrors::causedBy($exception));
    }
}
