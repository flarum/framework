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
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\Test;

class DependentMigrationRollbackTest extends TestCase
{
    protected string $path;
    protected array $packages = [];
    protected ?string $enabledBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = sys_get_temp_dir().'/flarum-migration-rollback-'.bin2hex(random_bytes(6));
        (new Filesystem())->makeDirectory($this->path.'/vendor/composer', 0777, true);
    }

    protected function tearDown(): void
    {
        $schema = $this->database()->getSchemaBuilder();

        foreach (['acme_top', 'acme_base', 'acme_links', 'acme_records'] as $table) {
            $schema->dropIfExists($table);
        }

        $this->database()->table('migrations')->where('extension', 'like', 'acme-%')->delete();
        $this->database()->table('settings')->where('key', 'like', 'acme_%')->delete();

        // DDL implicitly commits the transaction the harness opened on MySQL and MariaDB,
        // so restore the setting here, then give the harness a fresh transaction to roll back.
        if ($this->enabledBefore !== null) {
            $this->database()->table('settings')->updateOrInsert(['key' => 'extensions_enabled'], ['value' => $this->enabledBefore]);
        }

        $db = $this->app()->getContainer()->make('db');
        $db->connection()->disconnect();
        $db->connection()->reconnect();
        $db->connection()->beginTransaction();

        (new Filesystem())->deleteDirectory($this->path);
        parent::tearDown();
    }

    /** @param array<string, string> $migrations */
    protected function package(string $name, array $migrations, array $optional = [], array $require = []): void
    {
        $path = $this->path.'/vendor/acme/'.$name;
        (new Filesystem())->makeDirectory($migrations === [] ? $path : $path.'/migrations', 0777, true);

        foreach ($migrations as $file => $migration) {
            file_put_contents("$path/migrations/$file.php", '<?php '.$migration);
        }

        $this->packages[] = [
            'name' => 'acme/'.$name,
            'type' => 'flarum-extension',
            'version' => '1.0.0',
            'install-path' => '../acme/'.$name,
            'require' => array_fill_keys($require, '*'),
            'extra' => ['flarum-extension' => ['title' => $name, 'optional-dependencies' => $optional]],
        ];
    }

    protected function manager(): ExtensionManager
    {
        $container = $this->app()->getContainer();
        $settings = $container->make(SettingsRepositoryInterface::class);
        $this->enabledBefore ??= $settings->get('extensions_enabled', '[]');
        $settings->set('extensions_enabled', '[]');
        file_put_contents($this->path.'/vendor/composer/installed.json', json_encode(['packages' => $this->packages]));
        // The normal test manager freezes enabled IDs; exercise production state transitions instead.
        $manager = new ExtensionManager(
            $settings,
            new Paths(['base' => $this->path, 'public' => $this->path, 'storage' => $this->path, 'vendor' => $this->path.'/vendor']),
            $container,
            $container->make(Migrator::class),
            $container->make(Dispatcher::class),
            new Filesystem(),
            $container->make(MaintenanceMode::class),
        );
        $container->instance(ExtensionManager::class, $manager);

        return $manager;
    }

    /**
     * @param string $keys the migration's keys besides up and down, as PHP
     */
    protected function providerAndIntegration(string $keys = "'dependsOn' => ['acme-provider'],", bool $required = false): void
    {
        $this->package('provider', [
            '2026_01_01_000001_create_records' => <<<'PHP'
return \Flarum\Database\Migration::createTable('acme_records', function (\Illuminate\Database\Schema\Blueprint $table): void {
    $table->increments('id');
});
PHP,
        ]);

        $this->package('integration', [
            '2026_01_01_000001_create_links' => <<<'PHP'
return \Flarum\Database\Migration::createTable('acme_links', function (\Illuminate\Database\Schema\Blueprint $table): void {
    $table->unsignedInteger('record_id');
});
PHP,
            '2026_01_01_000002_reference_records' => <<<PHP
return [
    $keys
    'up' => fn (\\Illuminate\\Database\\Schema\\Builder \$schema) => \$schema->table('acme_links', fn (\\Illuminate\\Database\\Schema\\Blueprint \$table) => \$table->foreign('record_id')->references('id')->on('acme_records')->cascadeOnDelete()),
    'down' => fn (\\Illuminate\\Database\\Schema\\Builder \$schema) => \$schema->table('acme_links', fn (\\Illuminate\\Database\\Schema\\Blueprint \$table) => \$table->dropForeign(['record_id'])),
];
PHP,
        ], $required ? [] : ['acme/provider'], $required ? ['acme/provider'] : []);
    }

    protected function references(): bool
    {
        foreach ($this->database()->getSchemaBuilder()->getForeignKeys('acme_links') as $foreignKey) {
            if ($foreignKey['columns'] === ['record_id']) {
                return true;
            }
        }

        return false;
    }

    /** @return string[] */
    protected function ran(ExtensionManager $manager, string $extension): array
    {
        return $manager->getMigrator()->getRepository()->getRan($extension);
    }

    protected function purgeProvider(ExtensionManager $manager): void
    {
        if ($manager->isEnabled('acme-provider')) {
            $manager->disable('acme-provider');
        }

        $manager->migrateDown($manager->getExtension('acme-provider'));
    }

    #[Test]
    public function a_migration_that_depends_on_an_extension_waits_until_it_is_enabled(): void
    {
        $this->providerAndIntegration();
        $manager = $this->manager();
        $manager->enable('acme-integration');

        $this->assertFalse($this->references());
        $this->assertSame(['2026_01_01_000001_create_links'], $this->ran($manager, 'acme-integration'));

        $manager->enable('acme-provider');

        $this->assertTrue($this->references());
    }

    #[Test]
    public function purging_an_extension_first_rolls_back_the_migrations_that_depend_on_it(): void
    {
        $this->providerAndIntegration();
        $manager = $this->manager();
        $manager->enable('acme-provider');
        $manager->enable('acme-integration');
        $this->assertTrue($this->references());

        $this->purgeProvider($manager);

        $this->assertFalse($this->database()->getSchemaBuilder()->hasTable('acme_records'));
        $this->assertFalse($this->references());
        $this->assertSame(['2026_01_01_000001_create_links'], $this->ran($manager, 'acme-integration'));
        $this->assertSame([], $this->ran($manager, 'acme-provider'));
    }

    #[Test]
    public function enabling_the_extension_again_runs_the_rolled_back_migrations_again(): void
    {
        $this->providerAndIntegration();
        $manager = $this->manager();
        $manager->enable('acme-provider');
        $manager->enable('acme-integration');
        $this->purgeProvider($manager);

        $manager->enable('acme-provider');

        $this->assertTrue($this->references());
        $this->assertSame(['2026_01_01_000001_create_links', '2026_01_01_000002_reference_records'], $this->ran($manager, 'acme-integration'));
    }

    #[Test]
    public function rolling_back_an_extension_that_is_still_enabled_rolls_back_its_dependents_too(): void
    {
        $this->providerAndIntegration();
        $manager = $this->manager();
        $manager->enable('acme-provider');
        $manager->enable('acme-integration');

        $manager->migrateDown($manager->getExtension('acme-provider'));

        $this->assertFalse($this->references());
        $this->assertSame(['2026_01_01_000001_create_links'], $this->ran($manager, 'acme-integration'));
    }

    #[Test]
    public function a_disabled_dependent_is_rolled_back_too_and_runs_again_once_enabled(): void
    {
        $this->providerAndIntegration();
        $manager = $this->manager();
        $manager->enable('acme-provider');
        $manager->enable('acme-integration');
        $manager->disable('acme-integration');

        $this->purgeProvider($manager);

        $this->assertFalse($this->references());
        $this->assertSame(['2026_01_01_000001_create_links'], $this->ran($manager, 'acme-integration'));

        $manager->enable('acme-provider');
        $this->assertFalse($this->references());

        $manager->enable('acme-integration');
        $this->assertTrue($this->references());
    }

    #[Test]
    public function a_dependent_that_requires_the_extension_is_rolled_back_too(): void
    {
        $this->providerAndIntegration(required: true);
        $manager = $this->manager();
        $manager->enable('acme-provider');
        $manager->enable('acme-integration');
        $manager->disable('acme-integration');

        $this->purgeProvider($manager);

        $this->assertFalse($this->references());
        $this->assertSame(['2026_01_01_000001_create_links'], $this->ran($manager, 'acme-integration'));
    }

    #[Test]
    public function dependents_are_rolled_back_before_the_dependents_they_require(): void
    {
        $this->providerAndIntegration();
        $this->package('plain', []);
        $this->package('base', [
            '2026_01_01_000001_create_base' => <<<'PHP'
return \Flarum\Database\Migration::createTable('acme_base', function (\Illuminate\Database\Schema\Blueprint $table): void {
    $table->increments('id');
}, dependsOn: ['acme-provider']);
PHP,
        ], ['acme/provider']);
        // Requiring an extension without migrations must not put it out of order.
        $this->package('top', [
            '2026_01_01_000001_create_top' => <<<'PHP'
return \Flarum\Database\Migration::createTable('acme_top', function (\Illuminate\Database\Schema\Blueprint $table): void {
    $table->unsignedInteger('base_id');
});
PHP,
            '2026_01_01_000002_reference_base' => <<<'PHP'
return [
    'dependsOn' => ['acme-provider'],
    'up' => fn (\Illuminate\Database\Schema\Builder $schema) => $schema->table('acme_top', fn (\Illuminate\Database\Schema\Blueprint $table) => $table->foreign('base_id')->references('id')->on('acme_base')),
    'down' => fn (\Illuminate\Database\Schema\Builder $schema) => $schema->table('acme_top', fn (\Illuminate\Database\Schema\Blueprint $table) => $table->dropForeign(['base_id'])),
];
PHP,
        ], ['acme/provider'], ['acme/base', 'acme/plain']);
        $manager = $this->manager();
        $manager->enable('acme-provider');
        $manager->enable('acme-plain');
        $manager->enable('acme-base');
        $manager->enable('acme-top');
        $this->assertTrue($this->database()->getSchemaBuilder()->hasTable('acme_base'));

        $this->purgeProvider($manager);

        $this->assertFalse($this->database()->getSchemaBuilder()->hasTable('acme_base'));
        $this->assertSame(['2026_01_01_000001_create_top'], $this->ran($manager, 'acme-top'));
        $this->assertSame([], $this->ran($manager, 'acme-base'));
    }

    #[Test]
    public function a_dependent_with_its_own_condition_runs_only_when_both_hold(): void
    {
        $this->providerAndIntegration("'dependsOn' => ['acme-provider'], 'shouldRun' => \\Flarum\\Extension\\Condition::setting('acme_links_ready', '1'),");
        $manager = $this->manager();
        $manager->enable('acme-provider');
        $manager->enable('acme-integration');

        $this->assertFalse($this->references());

        $this->app()->getContainer()->make(SettingsRepositoryInterface::class)->set('acme_links_ready', '1');
        $manager->disable('acme-integration');
        $manager->enable('acme-integration');

        $this->assertTrue($this->references());
    }

    #[Test]
    public function conditional_migrations_that_do_not_declare_the_dependency_stay(): void
    {
        $this->providerAndIntegration();
        $this->package('bystander', [
            '2026_01_01_000001_note' => <<<'PHP'
return \Flarum\Database\Migration::addSettings(
    ['acme_bystander_ready' => '1'],
    shouldRun: \Flarum\Extension\Condition::extensionEnabled('acme-provider'),
);
PHP,
        ]);
        $manager = $this->manager();
        $manager->enable('acme-provider');
        $manager->enable('acme-integration');
        $manager->enable('acme-bystander');

        $this->purgeProvider($manager);

        $this->assertSame(['2026_01_01_000001_note'], $this->ran($manager, 'acme-bystander'));
        $this->assertSame('1', $this->database()->table('settings')->where('key', 'acme_bystander_ready')->value('value'));
    }
}
