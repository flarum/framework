<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\integration;

use Flarum\Foundation\Config;
use Flarum\Foundation\Event\ClearingCache;
use Flarum\Realtime\Websocket\Console\HaltCommand;
use Flarum\Realtime\Websocket\Settings;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;

class AppSecretStorageTest extends TestCase
{
    private const string KEY = 'flarum-realtime.app-secret';

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-realtime');
    }

    /**
     * The settings repository has no secret: the row is missing (code updated,
     * `migrate` not run yet) or the repository was loaded before it was written.
     */
    private function settingsWithNothingStored(ConnectionInterface $database): Settings
    {
        $repository = $this->createStub(SettingsRepositoryInterface::class);
        $repository->method('get')->willReturn(null);

        return new Settings($this->app()->getContainer()->make(Config::class), $repository, $database);
    }

    #[Test]
    public function a_missing_secret_is_generated_stored_and_shared(): void
    {
        $database = $this->app()->getContainer()->make(ConnectionInterface::class);
        $database->table('settings')->where('key', self::KEY)->delete();

        $first = $this->settingsWithNothingStored($database)->appSecret;
        $second = $this->settingsWithNothingStored($database)->appSecret;

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
        $this->assertSame($first, $second, 'A second process must pick up the first one\'s secret, not make its own.');
        $this->assertSame($first, $database->table('settings')->where('key', self::KEY)->value('value'));
    }

    #[Test]
    public function an_empty_stored_secret_is_replaced(): void
    {
        $database = $this->app()->getContainer()->make(ConnectionInterface::class);
        $database->table('settings')->updateOrInsert(['key' => self::KEY], ['value' => '']);

        $secret = $this->settingsWithNothingStored($database)->appSecret;

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);
        $this->assertSame($secret, $database->table('settings')->where('key', self::KEY)->value('value'));
    }

    #[Test]
    public function clearing_the_cache_signals_the_daemon_to_restart(): void
    {
        $container = $this->app()->getContainer();
        $cache = $container->make(Repository::class);
        $cache->forget(HaltCommand::KEY);

        $container->make(Dispatcher::class)->dispatch(new ClearingCache());

        $this->assertTrue($cache->has(HaltCommand::KEY));
    }

    #[Test]
    public function an_existing_stored_secret_is_kept(): void
    {
        $database = $this->app()->getContainer()->make(ConnectionInterface::class);
        $database->table('settings')->updateOrInsert(['key' => self::KEY], ['value' => 'kept-secret']);

        $this->assertSame('kept-secret', $this->settingsWithNothingStored($database)->appSecret);
    }
}
