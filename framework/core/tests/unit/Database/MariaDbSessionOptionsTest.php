<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Database;

use Flarum\Database\MariaDbSessionOptions;
use Flarum\Testing\unit\TestCase;
use PDO;
use PHPUnit\Framework\Attributes\Test;

class MariaDbSessionOptionsTest extends TestCase
{
    #[Test]
    public function it_does_nothing_for_other_drivers(): void
    {
        $config = ['driver' => 'mysql', 'options' => []];
        MariaDbSessionOptions::apply($config);

        $this->assertSame([], $config['options']);
    }

    #[Test]
    public function it_appends_the_snapshot_isolation_init_command_for_mariadb(): void
    {
        $config = [
            'driver' => 'mariadb',
            'options' => [
                PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
            ],
        ];

        MariaDbSessionOptions::apply($config);

        $this->assertStringContainsString(
            'innodb_snapshot_isolation = OFF',
            (string) $config['options'][PDO::MYSQL_ATTR_INIT_COMMAND]
        );
        $this->assertStringContainsString('SET NAMES utf8mb4', $config['options'][PDO::MYSQL_ATTR_INIT_COMMAND]);
    }

    #[Test]
    public function it_does_not_duplicate_the_snapshot_isolation_command(): void
    {
        $config = [
            'driver' => 'mariadb',
            'options' => [
                PDO::MYSQL_ATTR_INIT_COMMAND => MariaDbSessionOptions::INIT_COMMAND,
            ],
        ];

        MariaDbSessionOptions::apply($config);

        $this->assertSame(
            MariaDbSessionOptions::INIT_COMMAND,
            $config['options'][PDO::MYSQL_ATTR_INIT_COMMAND]
        );
    }

    #[Test]
    public function it_supports_laravel_style_nested_options(): void
    {
        $config = [
            'driver' => 'mariadb',
            'options' => [
                'options' => [
                    'init_command' => 'SET time_zone="+00:00"',
                ],
            ],
        ];

        MariaDbSessionOptions::apply($config);

        $this->assertStringContainsString(
            'innodb_snapshot_isolation = OFF',
            (string) $config['options']['options']['init_command']
        );
    }
}