<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\database;

use Flarum\Database\DatabaseRequirements;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class MariaDbSnapshotIsolationTest extends TestCase
{
    #[Test]
    public function the_connection_turns_snapshot_isolation_off_on_modern_mariadb(): void
    {
        $this->app();

        $db = $this->database();

        if ($db->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('MariaDB session snapshot settings apply only to MariaDB.');
        }

        $version = DatabaseRequirements::normaliseVersion(
            (string) $db->selectOne('select version() as v')->v,
            true
        );

        if ($version === null || version_compare($version, '11.6.2', '<')) {
            $this->markTestSkipped('innodb_snapshot_isolation defaults apply from MariaDB 11.6.2.');
        }

        try {
            $value = $db->selectOne('SELECT @@SESSION.innodb_snapshot_isolation AS v');
        } catch (\Throwable) {
            $this->markTestSkipped('This MariaDB build has no innodb_snapshot_isolation session variable.');

            return;
        }

        $this->assertEquals(
            'OFF',
            strtoupper((string) $value->v),
            'Flarum should disable snapshot isolation for its connection on MariaDB 11.6.2+.'
        );
    }
}
