<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\database;

use Flarum\Database\Migrator;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\MaintenanceMode;
use Flarum\Foundation\Paths;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Testing\integration\Extend\OverrideExtensionManagerForTests;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\Test;

class MigrationSettingsCacheTest extends TestCase
{
    protected string $path;
    protected array $packages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = sys_get_temp_dir().'/flarum-migration-settings-'.bin2hex(random_bytes(6));
        (new Filesystem())->makeDirectory($this->path.'/vendor/composer', 0777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->path);
        parent::tearDown();
    }

    protected function package(string $name, string $migration, array $optional = []): void
    {
        $path = $this->path.'/vendor/acme/'.$name;
        (new Filesystem())->makeDirectory($path.'/migrations', 0777, true);
        file_put_contents($path.'/migrations/2026_01_01_000001_'.$name.'.php', '<?php '.$migration);
        $this->packages[] = [
            'name' => 'acme/'.$name,
            'type' => 'flarum-extension',
            'version' => '1.0.0',
            'install-path' => '../acme/'.$name,
            'extra' => ['flarum-extension' => ['title' => $name, 'optional-dependencies' => $optional]],
        ];
        file_put_contents($this->path.'/vendor/composer/installed.json', json_encode(['packages' => $this->packages]));
    }

    protected function manager(): ExtensionManager
    {
        $container = $this->app()->getContainer();
        $settings = $this->settings();
        $settings->set('extensions_enabled', '[]');
        $manager = new ExtensionManager(
            $settings,
            $this->paths(),
            $container,
            $container->make(Migrator::class),
            $container->make(Dispatcher::class),
            new Filesystem(),
            $container->make(MaintenanceMode::class),
        );
        $container->instance(ExtensionManager::class, $manager);

        return $manager;
    }

    protected function paths(): Paths
    {
        return new Paths(['base' => $this->path, 'public' => $this->path.'/public', 'storage' => $this->path.'/storage', 'vendor' => $this->path.'/vendor']);
    }

    protected function settings(): SettingsRepositoryInterface
    {
        return $this->app()->getContainer()->make(SettingsRepositoryInterface::class);
    }

    #[Test]
    public function settings_added_by_an_extensions_migrations_are_read_in_the_same_process(): void
    {
        $this->package('example', "return \\Flarum\\Database\\Migration::addSettings(['acme.example' => '1']);");
        $manager = $this->manager();
        $this->assertNull($this->settings()->get('acme.example'));

        $manager->enable('acme-example');

        $this->assertSame('1', $this->settings()->get('acme.example'));
    }

    #[Test]
    public function settings_removed_by_rolling_back_an_extensions_migrations_are_gone_in_the_same_process(): void
    {
        $this->package('example', "return \\Flarum\\Database\\Migration::addSettings(['acme.example' => '1']);");
        $manager = $this->manager();
        $manager->enable('acme-example');
        $manager->disable('acme-example');
        $this->assertSame('1', $this->settings()->get('acme.example'));

        $manager->migrateDown($manager->getExtension('acme-example'));

        $this->assertNull($this->settings()->get('acme.example'));
    }

    #[Test]
    public function settings_added_by_conditional_migrations_are_read_in_the_same_process(): void
    {
        // Disabling runs only the conditional migrations, with no migrate() before them.
        $this->package('integration', <<<'PHP'
return \Flarum\Database\Migration::addSettings(
    ['acme.fallback' => '1'],
    shouldRun: \Flarum\Extension\Condition::extensionDisabled('acme-provider'),
);
PHP, ['acme/provider']);
        $this->package('provider', "return \\Flarum\\Database\\Migration::addSettings(['acme.provider' => '1']);");
        $manager = $this->manager();
        $manager->enable('acme-provider');
        $manager->enable('acme-integration');
        $this->assertNull($this->settings()->get('acme.fallback'));

        $manager->disable('acme-provider');

        $this->assertSame('1', $this->settings()->get('acme.fallback'));
    }

    #[Test]
    public function the_test_harness_boots_with_the_settings_of_the_extensions_it_migrates(): void
    {
        $this->package('example', "return \\Flarum\\Database\\Migration::addSettings(['acme.example' => '1']);");
        file_put_contents($this->path.'/composer.json', json_encode(['name' => 'acme/harness', 'type' => 'project']));
        $this->assertNull($this->settings()->get('acme.example'));
        $scope = clone $this->app()->getContainer();
        $scope->instance(Container::class, $scope);
        $scope->instance(Paths::class, $this->paths());
        $scope->forgetInstance(ExtensionManager::class);
        $scope->forgetInstance(Migrator::class);

        (new OverrideExtensionManagerForTests(['acme-example']))->extend($scope);

        $this->assertSame('1', $scope->make(SettingsRepositoryInterface::class)->get('acme.example'));
    }
}
