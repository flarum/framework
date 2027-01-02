<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Database;

use Flarum\Database\Exception\MigrationKeyMissing;
use Flarum\Extension\Condition;
use Flarum\Extension\Extension;
use Flarum\Extension\ExtensionManager;
use Flarum\Install\DatabaseConfig;
use Flarum\Settings\DatabaseSettingsRepository;
use Flarum\Settings\DefaultSettingsRepository;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Container\Container as ContainerImplementation;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * @internal
 */
class Migrator
{
    protected ?OutputInterface $output = null;

    public function __construct(
        protected MigrationRepositoryInterface $repository,
        protected ConnectionInterface $connection,
        protected Filesystem $files,
        protected ?Container $container = null
    ) {
    }

    /**
     * Run the outstanding migrations at a given path.
     */
    public function run(string $path, ?Extension $extension = null, bool $conditionalOnly = false): void
    {
        $files = $this->getMigrationFiles($path);

        $ran = $this->repository->getRan($extension?->getId());

        $migrations = array_diff($files, $ran);

        $this->runMigrationList($path, $migrations, $extension, $conditionalOnly);
    }

    public function runMigrationList(string $path, array $migrations, ?Extension $extension = null, bool $conditionalOnly = false): void
    {
        // First we will just make sure that there are any migrations to run. If there
        // aren't, we will just make a note of it to the developer so they're aware
        // that all the migrations have been run against this database system.
        if (count($migrations) === 0) {
            $this->note('<info>Nothing to migrate.</info>');

            return;
        }

        // Once we have the array of migrations, we will spin through them and run the
        // migrations "up" so the changes are made to the databases. We'll then log
        // that the migration was run so we don't repeat it next time we execute.
        $this->runUpMigrations($migrations, $path, $extension, $conditionalOnly);
    }

    protected function runUpMigrations(array $migrations, string $path, ?Extension $extension = null, bool $conditionalOnly = false): void
    {
        $process = function () use ($migrations, $path, $extension, $conditionalOnly): void {
            foreach ($migrations as $migration) {
                if (! $this->runUp($path, $migration, $extension, $conditionalOnly)) {
                    break;
                }
            }
        };

        // PgSQL allows DDL statements in transactions.
        if ($this->connection->getDriverName() === 'pgsql') {
            $this->connection->transaction($process);
        } else {
            $process();
        }
    }

    /**
     * @param array<string, array> $resolved migrations already resolved, by file
     */
    protected function runDownMigrations(array $migrations, string $path, ?Extension $extension = null, array $resolved = []): void
    {
        $process = function () use ($migrations, $path, $extension, $resolved): void {
            foreach ($migrations as $migration) {
                $this->runDown($path, $migration, $extension, $resolved[$migration] ?? null);
            }
        };

        // PgSQL allows DDL statements in transactions.
        if ($this->connection->getDriverName() === 'pgsql') {
            $this->connection->transaction($process);
        } else {
            $process();
        }
    }

    /**
     * Run "up" a migration instance.
     */
    protected function runUp(string $path, string $file, ?Extension $extension = null, bool $conditionalOnly = false): bool
    {
        try {
            $migration = $this->resolve($path, $file);
            $condition = $this->condition($migration);

            if ($conditionalOnly && $condition === null) {
                return false;
            }

            if ($condition !== null && ! $this->shouldRun($condition)) {
                $this->note("<comment>Skipped:</comment> $file");

                return true;
            }

            $this->runResolvedMigration($migration, $path, $file);

            // Once we have run a migrations class, we will log that it was run in this
            // repository so that we don't try to run it next time we do a migration
            // in the application. A migration repository keeps the migrate order.
            $this->repository->log($file, $extension?->getId());

            $this->note("<info>Migrated:</info> $file");

            return true;
        } catch (Throwable $exception) {
            if (! $conditionalOnly) {
                throw $exception;
            }

            $owner = $extension?->getId() ?? 'core';

            throw new RuntimeException("Conditional migration $owner:$file failed: ".$exception->getMessage(), 0, $exception);
        }
    }

    protected function condition(array $migration): callable|bool|null
    {
        $dependsOn = $migration['dependsOn'] ?? [];

        if ($dependsOn === []) {
            return $migration['shouldRun'] ?? null;
        }

        $enabled = Condition::extensionsEnabled($dependsOn);

        return isset($migration['shouldRun']) ? Condition::all($enabled, $migration['shouldRun']) : $enabled;
    }

    protected function shouldRun(callable|bool $condition): bool
    {
        if (is_bool($condition)) {
            return $condition;
        }

        $container = $this->container ?? ContainerImplementation::getInstance();
        $schema = $this->connection->getSchemaBuilder();
        $context = $container->bound(MigrationContext::class)
            ? $container->make(MigrationContext::class)
            : new MigrationContext(
                $schema,
                $container->bound(ExtensionManager::class) ? $container->make(ExtensionManager::class)->getEnabled() : [],
                new DefaultSettingsRepository(
                    new DatabaseSettingsRepository($this->connection),
                    $container->bound(ExtensionManager::class)
                        ? $container->make(ExtensionManager::class)->getSettingsDefaults()
                        : ($container->bound('flarum.settings.default') ? $container->make('flarum.settings.default') : new Collection()),
                ),
            );

        $context->refreshSettingsDefaults();
        $container = clone $container;
        $container->instance(Container::class, $container);
        $container->instance(SettingsRepositoryInterface::class, $context->settings);
        $container->instance(MigrationContext::class, $context);
        $container->instance(Builder::class, $context->schema);

        return (bool) $container->call($condition, [
            'schema' => $schema,
            Builder::class => $schema,
            Container::class => $container,
            MigrationContext::class => $context,
            SettingsRepositoryInterface::class => $context->settings,
        ]);
    }

    /**
     * Rolls back the applied migrations that declare a dependency on the given extension.
     *
     * @param string[]|null $ran the owner's applied migrations, when already known
     * @return string[] the migrations rolled back, newest first
     */
    public function rollbackDependents(string $path, ?Extension $extension, string $dependencyId, ?array $ran = null): array
    {
        $dependents = [];

        $owner = $extension?->getId() ?? 'core';

        foreach (array_reverse($ran ?? $this->repository->getRan($extension?->getId())) as $file) {
            // Loading a migration runs its file: leave out the ones that can't declare this dependency.
            if (! $this->files->exists("$path/$file.php") || ! str_contains($this->files->get("$path/$file.php"), $dependencyId)) {
                continue;
            }

            try {
                $migration = $this->resolve($path, $file);
            } catch (Throwable $exception) {
                throw new RuntimeException("Migration $owner:$file could not be loaded: ".$exception->getMessage(), 0, $exception);
            }

            if (in_array($dependencyId, $migration['dependsOn'] ?? [], true)) {
                $dependents[$file] = $migration;
            }
        }

        if ($dependents !== []) {
            $this->note("<comment>Rolling back $owner migrations that depend on $dependencyId</comment>");

            $this->runDownMigrations(array_keys($dependents), $path, $extension, $dependents);
        }

        return array_keys($dependents);
    }

    /**
     * Rolls all the currently applied migrations back.
     */
    public function reset(string $path, ?Extension $extension = null): int
    {
        $migrations = array_reverse($this->repository->getRan(
            $extension?->getId()
        ));

        $count = count($migrations);

        if ($count === 0) {
            $this->note('<info>Nothing to rollback.</info>');
        } else {
            $this->runDownMigrations($migrations, $path, $extension);
        }

        return $count;
    }

    /**
     * Run "down" a migration instance.
     */
    protected function runDown(string $path, string $file, ?Extension $extension = null, ?array $migration = null): void
    {
        $this->runResolvedMigration($migration ?? $this->resolve($path, $file), $path, $file, 'down');

        // Once we have successfully run the migration "down" we will remove it from
        // the migration repository, so it will be considered to have not been run
        // by the application then will be able to fire by any later operation.
        $this->repository->delete($file, $extension?->getId());

        $this->note("<info>Rolled back:</info> $file");
    }

    /**
     * Runs a closure migration based on the migrate direction.
     *
     * @throws MigrationKeyMissing
     */
    protected function runClosureMigration(array $migration, string $direction = 'up'): void
    {
        if (array_key_exists($direction, $migration)) {
            call_user_func($migration[$direction], $this->connection->getSchemaBuilder());
        } else {
            throw new MigrationKeyMissing($direction);
        }
    }

    protected function runResolvedMigration(array $migration, string $path, string $file, string $direction = 'up'): void
    {
        try {
            $this->runClosureMigration($migration, $direction);
        } catch (MigrationKeyMissing $exception) {
            throw $exception->withFile("$path/$file.php");
        }
    }

    /**
     * Get all of the migration files in a given path.
     */
    public function getMigrationFiles(string $path): array
    {
        $files = $this->files->glob($path.'/*_*.php');

        if ($files === false) {
            return [];
        }

        $files = array_map(function ($file): string {
            return str_replace('.php', '', basename($file));
        }, $files);

        // Once we have all of the formatted file names we will sort them and since
        // they all start with a timestamp this should give us the migrations in
        // the order they were actually created by the application developers.
        sort($files);

        return $files;
    }

    /**
     * Resolve a migration instance from a file.
     *
     * @throws FileNotFoundException|RuntimeException
     */
    public function resolve(string $path, string $file): array
    {
        $migration = "$path/$file.php";

        if ($this->files->exists($migration)) {
            $migrationContents = $this->files->getRequire($migration);

            if (! is_array($migrationContents)) {
                throw new RuntimeException('Migration must return an array with up and down keys');
            }

            return $migrationContents;
        }

        return [];
    }

    /**
     * Initialize the Flarum database from a schema dump.
     *
     * @param string $path to the directory containing the dump.
     */
    public function installFromSchema(string $path, DatabaseConfig $dbConfig): bool
    {
        $driver = $dbConfig->toArray()['driver'];
        $pgSearchPath = $dbConfig->toArray()['search_path'] ?? 'public';

        $schemaPath = "$path/$driver-install.dump";

        if (! file_exists($schemaPath)) {
            return false;
        }

        $startTime = microtime(true);

        $dump = file_get_contents($schemaPath);

        $dumpWithoutComments = preg_replace('/^--.*$/m', '', $dump);

        $this->connection->getSchemaBuilder()->disableForeignKeyConstraints();

        foreach (explode(';', $dumpWithoutComments) as $statement) {
            $statement = trim($statement);

            if (empty($statement) || str_starts_with($statement, '/*')) {
                continue;
            }

            $statement = str_replace(
                'db_prefix_',
                $this->connection->getTablePrefix() ?? '',
                $statement
            );

            if ($driver === 'pgsql' && $pgSearchPath != 'public') {
                $statement = preg_replace('/(public)([\s.;])/', "$pgSearchPath\$2", $statement);
            }

            $this->connection->statement($statement);
        }

        if ($driver === 'pgsql') {
            $this->connection->statement("SELECT pg_catalog.set_config('search_path', '$pgSearchPath', false)");
        }

        $this->connection->getSchemaBuilder()->enableForeignKeyConstraints();

        $runTime = number_format((microtime(true) - $startTime) * 1000, 2);
        $this->note('<info>Loaded stored database schema.</info> ('.$runTime.'ms)');

        return true;
    }

    public function setOutput(OutputInterface $output): static
    {
        $this->output = $output;

        return $this;
    }

    protected function note(string $message): void
    {
        $this->output?->writeln($message);
    }

    /**
     * Get the migration repository instance.
     */
    public function getRepository(): MigrationRepositoryInterface
    {
        return $this->repository;
    }

    public function repositoryExists(): bool
    {
        return $this->repository->repositoryExists();
    }
}
