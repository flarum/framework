<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Websocket;

use Flarum\Foundation\Config;
use Flarum\Realtime\Websocket\Settings;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Validation\Factory as ValidationFactoryContract;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use PHPUnit\Framework\TestCase;

final class AppSecretTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Settings::toArray() validates through the container.
        $container = new Container();
        $container->instance(
            ValidationFactoryContract::class,
            new ValidationFactory(new Translator(new ArrayLoader(), 'en'))
        );
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    private function settings(array $configData, ?string $storedSecret): Settings
    {
        $repository = $this->createStub(SettingsRepositoryInterface::class);
        $repository->method('get')->willReturnCallback(
            fn (string $key): ?string => $key === 'flarum-realtime.app-secret' ? $storedSecret : null
        );

        // A stored or configured secret must not touch the database directly.
        $database = $this->createMock(ConnectionInterface::class);
        $database->expects($this->never())->method('table');

        return new Settings(new Config($configData + ['url' => 'http://localhost']), $repository, $database);
    }

    public function test_secret_comes_from_the_stored_value_not_the_database_password(): void
    {
        $settings = $this->settings([], 'a-stored-random-secret');

        $this->assertSame('a-stored-random-secret', $settings->appSecret);
    }

    public function test_config_override_wins_over_the_stored_value(): void
    {
        $settings = $this->settings(
            ['websocket' => ['app-secret' => 'from-config']],
            'a-stored-random-secret'
        );

        $this->assertSame('from-config', $settings->appSecret);
    }

    public function test_config_override_is_used_without_generating_a_stored_secret(): void
    {
        $settings = $this->settings(['websocket' => ['app-secret' => 'from-config']], null);

        $this->assertSame('from-config', $settings->appSecret);
    }
}
