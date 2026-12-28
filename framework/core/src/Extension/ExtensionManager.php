<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extension;

use Flarum\Database\MigrationContext;
use Flarum\Database\Migrator;
use Flarum\Extension\Event\Disabled;
use Flarum\Extension\Event\Disabling;
use Flarum\Extension\Event\Enabled;
use Flarum\Extension\Event\Enabling;
use Flarum\Extension\Event\Uninstalled;
use Flarum\Extension\Exception\CircularDependenciesException;
use Flarum\Extension\Exception\UnreadableManifestException;
use Flarum\Foundation\MaintenanceMode;
use Flarum\Foundation\Paths;
use Flarum\Settings\DatabaseSettingsRepository;
use Flarum\Settings\DefaultSettingsRepository;
use Flarum\Settings\MemoryCacheSettingsRepository;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Builder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class ExtensionManager
{
    /**
     * @var Collection<string, Extension>|null
     */
    protected ?Collection $extensions = null;

    /** @var string[]|null */
    protected ?array $pendingEnabledExtensions = null;

    protected ?string $enabledSetting = null;

    /** @var string[] */
    protected array $enabledIdsFromSetting = [];

    public function __construct(
        protected SettingsRepositoryInterface $config,
        protected Paths $paths,
        protected Container $container,
        protected Migrator $migrator,
        protected Dispatcher $dispatcher,
        protected Filesystem $filesystem,
        protected MaintenanceMode $maintenance,
    ) {
    }

    /**
     * @return Collection<string, Extension>
     */
    public function getExtensions(): Collection
    {
        if (is_null($this->extensions)) {
            $manifest = $this->paths->vendor.'/composer/installed.json';

            if (! $this->filesystem->exists($manifest)) {
                throw UnreadableManifestException::missing($manifest);
            }

            /** @var Collection<string, Extension> $extensions */
            $extensions = new Collection();

            // Load all packages installed by composer.
            $installed = json_decode($this->filesystem->get($manifest), true);

            if (! is_array($installed)) {
                throw UnreadableManifestException::unparsable($manifest);
            }

            // Composer 2.0 changes the structure of the installed.json manifest
            $installed = $installed['packages'] ?? $installed;

            if (! is_array($installed)) {
                throw UnreadableManifestException::unparsable($manifest);
            }

            // We calculate and store a set of composer package names for all installed Flarum extensions,
            // so we know what is and isn't a flarum extension in `calculateDependencies`.
            // Using keys of an associative array allows us to do these checks in constant time.
            $installedSet = [];

            $composerJsonConfs = [];

            foreach ($installed as $package) {
                $name = Arr::get($package, 'name');
                if (empty($name)) {
                    continue;
                }

                $packagePath = isset($package['install-path'])
                    ? $this->paths->vendor.'/composer/'.$package['install-path']
                    : $this->paths->vendor.'/'.$name;

                if (Arr::get($package, 'type') === 'flarum-extension' && str_contains($name, '/')) {
                    $composerJsonConfs[$packagePath] = $package;
                }

                if ($subExtConfs = $this->subExtensionConfsFromJson($package, $packagePath)) {
                    $composerJsonConfs = array_merge($composerJsonConfs, $subExtConfs);
                }
            }

            foreach ($composerJsonConfs as $path => $package) {
                $installedSet[Arr::get($package, 'name')] = true;
                $extension = $this->extensionFromJson($package, $path);
                $extensions->put($extension->getId(), $extension);
            }

            foreach ($extensions as $extension) {
                $extension->calculateDependencies($installedSet);
            }

            $this->extensions = $extensions->sortBy(function ($extension) {
                return $extension->getTitle();
            });
        }

        return $this->extensions;
    }

    /**
     * Returns a flat list of all installed composer package names (including non-extension packages).
     * Useful for checking whether a suggested package is already installed.
     *
     * @return string[]
     */
    public function getInstalledPackageNames(): array
    {
        if (! $this->filesystem->exists($this->paths->vendor.'/composer/installed.json')) {
            return [];
        }

        $installed = json_decode($this->filesystem->get($this->paths->vendor.'/composer/installed.json'), true);
        $installed = $installed['packages'] ?? $installed;

        return array_values(array_filter(array_column($installed, 'name')));
    }

    public function getExtensionsById(array $ids): Collection
    {
        return $this->getExtensions()->filter(function (Extension $extension) use ($ids): bool {
            return in_array($extension->getId(), $ids);
        });
    }

    public function getExtension(string $name): ?Extension
    {
        return $this->getExtensions()->get($name);
    }

    /**
     * @internal
     */
    public function enable(string $name): void
    {
        if ($this->isEnabled($name)) {
            return;
        }

        $extension = $this->getExtension($name);

        $missingDependencies = [];
        $enabledIds = $this->getEnabled();
        foreach ($extension->getExtensionDependencyIds() as $dependencyId) {
            if (! in_array($dependencyId, $enabledIds)) {
                $missingDependencies[] = $this->getExtension($dependencyId);
            }
        }

        if ($missingDependencies !== []) {
            throw new Exception\MissingDependenciesException($extension, $missingDependencies);
        }

        $this->dispatcher->dispatch(new Enabling($extension));

        $enabledExtensions = $this->getEnabledExtensions();
        $enabledExtensions[$extension->getId()] = $extension;
        $enabledExtensions = $this->sortDependencies($enabledExtensions);
        $this->pendingEnabledExtensions = array_map(fn (Extension $enabled): string => $enabled->getId(), $enabledExtensions);

        try {
            $this->migrate($extension);
            $this->migrateConditional();
            $this->publishAssets($extension);
            $this->setEnabledExtensions($enabledExtensions);
        } finally {
            $this->pendingEnabledExtensions = null;
        }

        $extension->enable($this->container);

        $this->dispatcher->dispatch(new Enabled($extension));
    }

    /**
     * @internal
     */
    public function disable(string $name): void
    {
        $extension = $this->getExtension($name);
        $enabledExtensions = $this->getEnabledExtensions();

        if (($k = array_search($extension, $enabledExtensions)) === false) {
            return;
        }

        $dependentExtensions = [];

        foreach ($enabledExtensions as $possibleDependent) {
            if (in_array($extension->getId(), $possibleDependent->getExtensionDependencyIds())) {
                $dependentExtensions[] = $possibleDependent;
            }
        }

        if ($dependentExtensions !== []) {
            throw new Exception\DependentExtensionsException($extension, $dependentExtensions);
        }

        $this->dispatcher->dispatch(new Disabling($extension));

        unset($enabledExtensions[$k]);
        $enabledExtensions = $this->sortDependencies($enabledExtensions);
        $this->pendingEnabledExtensions = array_map(fn (Extension $enabled): string => $enabled->getId(), $enabledExtensions);

        try {
            $this->migrateConditional();
            $this->setEnabledExtensions($enabledExtensions);
        } finally {
            $this->pendingEnabledExtensions = null;
        }

        $extension->disable($this->container);

        $this->dispatcher->dispatch(new Disabled($extension));
    }

    /**
     * @internal
     */
    public function uninstall(string $name): void
    {
        $extension = $this->getExtension($name);

        $this->disable($name);

        $this->migrateDown($extension);

        $this->unpublishAssets($extension);

        $extension->setInstalled(false);

        $this->dispatcher->dispatch(new Uninstalled($extension));
    }

    /**
     * Copy the assets from an extension's assets directory into public view.
     */
    protected function publishAssets(Extension $extension): void
    {
        $extension->copyAssetsTo($this->getAssetsFilesystem());
    }

    /**
     * Delete an extension's assets from public view.
     */
    protected function unpublishAssets(Extension $extension): void
    {
        $this->getAssetsFilesystem()->deleteDirectory('extensions/'.$extension->getId());
    }

    /**
     * Get the path to an extension's published asset.
     */
    public function getAsset(Extension $extension, string $path): string
    {
        return $this->getAssetsFilesystem()->url($extension->getId()."/$path");
    }

    /**
     * Get an instance of the `assets` filesystem.
     * This is resolved dynamically because Flarum's filesystem configuration
     * might not be booted yet when the ExtensionManager singleton initializes.
     */
    protected function getAssetsFilesystem(): Cloud
    {
        return resolve('filesystem')->disk('flarum-assets');
    }

    /**
     * Runs the database migrations for the extension.
     *
     * @internal
     */
    public function migrate(Extension $extension, string $direction = 'up'): ?int
    {
        $this->container->bind(Builder::class, function ($container) {
            return $container->make(ConnectionInterface::class)->getSchemaBuilder();
        });

        try {
            return $extension->migrate($this->migrator, $direction);
        } finally {
            $this->flushSettingsCache();
        }
    }

    /** @internal */
    public function getSettingsDefaults(): Collection
    {
        $defaults = clone $this->container->make('flarum.settings.default');
        $enabledIds = $this->getEnabled();
        $registered = $this->container->make('flarum.settings.default.extensions');
        $defaults->forget($registered->filter(fn (array $source): bool => $source['declarative'] || ! in_array($source['extension'], $enabledIds))->keys()->all());
        $scope = clone $this->container;
        $schema = $this->container->make(ConnectionInterface::class)->getSchemaBuilder();
        $settings = new DefaultSettingsRepository(new DatabaseSettingsRepository($schema->getConnection()), $defaults);
        $scope->instance(Container::class, $scope);
        $scope->instance('flarum.settings.default', $defaults);
        $scope->instance(SettingsRepositoryInterface::class, $settings);
        $scope->instance(Builder::class, $schema);
        $scope->instance(MigrationContext::class, new MigrationContext($schema, $enabledIds, $settings));

        foreach ($this->getEnabledExtensions() as $extension) {
            $extension->getSettingsDefaults($scope, $defaults);
        }

        return $defaults;
    }

    /** @internal */
    public function migrateConditional(): void
    {
        try {
            foreach ($this->getEnabledExtensions() as $extension) {
                if ($extension->hasMigrations()) {
                    $this->migrator->run($extension->getPath().'/migrations', $extension, conditionalOnly: true);
                }
            }
        } finally {
            $this->flushSettingsCache();
        }
    }

    /**
     * Migrations write settings straight to the database, past the in-memory cache.
     */
    protected function flushSettingsCache(): void
    {
        if ($this->container->resolved(MemoryCacheSettingsRepository::class)) {
            $this->container->make(MemoryCacheSettingsRepository::class)->flush();
        }
    }

    /**
     * Runs the database migrations to reset the database to its old state.
     *
     * @internal
     */
    public function migrateDown(Extension $extension): void
    {
        $this->rollbackDependentMigrations($extension);

        $this->migrate($extension, 'down');
    }

    /**
     * Other extensions' migrations that declare `dependsOn` this one can hold on to its
     * schema (a foreign key to one of its tables), so they go first. Being unrecorded,
     * they are reconsidered when this extension is next enabled.
     */
    protected function rollbackDependentMigrations(Extension $extension): void
    {
        $installed = $this->getExtensions()
            ->keyBy(fn (Extension $candidate): string => $candidate->getId())
            ->all();

        // Dependents before their dependencies. Extensions caught in a cycle can't be
        // placed, but may still have migrations to roll back, so they follow.
        $ordered = array_reverse(static::resolveExtensionOrder($installed)['valid']);
        $unplaced = array_diff_key($installed, array_flip(array_map(fn (Extension $placed): string => $placed->getId(), $ordered)));
        $ordered = [...$ordered, ...array_values($unplaced)];

        $ran = $this->migrator->getRepository()->getRanByExtension();

        try {
            foreach ($ordered as $dependent) {
                if ($dependent->getId() !== $extension->getId() && isset($ran[$dependent->getId()])) {
                    $this->migrator->rollbackDependents($dependent->getPath().'/migrations', $dependent, $extension->getId(), $ran[$dependent->getId()]);
                }
            }
        } finally {
            $this->flushSettingsCache();
        }
    }

    /**
     * The database migrator.
     */
    public function getMigrator(): Migrator
    {
        return $this->migrator;
    }

    /**
     * @return Extension[]
     */
    public function getEnabledExtensions(): array
    {
        $enabled = [];
        $extensions = $this->getExtensions();

        foreach ($this->getEnabled() as $id) {
            if (isset($extensions[$id])) {
                $enabled[$id] = $extensions[$id];
            }
        }

        return $enabled;
    }

    /**
     * Call on all enabled extensions to extend the Flarum application.
     */
    public function extend(Container $container): void
    {
        $extensions = $this->getEnabledExtensions();

        if ($this->maintenance->inSafeMode()) {
            $safeModeExtensions = $this->maintenance->safeModeExtensions();

            $extensions = array_filter($extensions, function (Extension $extension) use ($safeModeExtensions): bool {
                return in_array($extension->getId(), $safeModeExtensions, true);
            });

            $extensions = $this->sortDependencies($extensions);
        }

        foreach ($extensions as $extension) {
            $extension->extend($container);
        }
    }

    /**
     * The id's of the enabled extensions.
     *
     * @return string[]
     */
    public function getEnabled(): array
    {
        return $this->pendingEnabledExtensions
            ?? ($this->container->bound(MigrationContext::class) ? $this->container->make(MigrationContext::class)->enabledExtensionIds : null)
            ?? $this->getEnabledFromSetting();
    }

    /**
     * Skips ids that aren't installed, but leaves them in the setting until `migrate` runs.
     *
     * @return string[]
     */
    protected function getEnabledFromSetting(): array
    {
        $setting = (string) $this->config->get('extensions_enabled');

        // Compared with the setting itself, as Bisect and others write it without going through this class.
        if ($this->enabledSetting !== $setting) {
            $this->enabledIdsFromSetting = array_values(array_filter(
                json_decode($setting, true) ?? [],
                fn ($id) => $this->getExtensions()->has($id)
            ));
            $this->enabledSetting = $setting;
        }

        return $this->enabledIdsFromSetting;
    }

    /**
     * Re-sort and persist the enabled extension order based on current composer.json dependency
     * declarations. Call this after a composer update so that any new or changed
     * optional-dependencies are reflected without requiring a manual enable/disable cycle.
     *
     * @throws CircularDependenciesException
     */
    public function syncExtensionOrder(): void
    {
        $this->setEnabledExtensions($this->getEnabledExtensions());
    }

    /**
     * Persist the currently enabled extensions.
     *
     * @param Extension[] $enabledExtensions
     * @throws CircularDependenciesException
     */
    protected function setEnabledExtensions(array $enabledExtensions): void
    {
        $this->config->set('extensions_enabled', json_encode(array_map(function (Extension $extension): string {
            return $extension->getId();
        }, $this->sortDependencies($enabledExtensions))));
    }

    /**
     * Apply a topological sort to the extensions to ensure that they are in the correct order.
     *
     * @param Extension[] $extensions
     * @return Extension[]
     * @throws CircularDependenciesException
     */
    public function sortDependencies(array $extensions): array
    {
        $resolved = static::resolveExtensionOrder($extensions);

        if (! empty($resolved['circularDependencies'])) {
            throw new Exception\CircularDependenciesException(
                $this->getExtensionsById($resolved['circularDependencies'])->values()->all()
            );
        }

        return $resolved['valid'];
    }

    public function isEnabled(string $extension): bool
    {
        return in_array($extension, $this->getEnabled(), true) && $this->getExtensions()->has($extension);
    }

    /**
     * Returns the titles of the extensions passed.
     *
     * @param Extension[] $extensions
     * @return string[]
     */
    public static function pluckTitles(array $extensions): array
    {
        return array_map(function (Extension $extension): string {
            return $extension->getTitle();
        }, $extensions);
    }

    /**
     * Sort a list of extensions so that they are properly resolved in respect to order.
     * Effectively just topological sorting.
     *
     * @param Extension[] $extensionList
     *
     * @return array{valid: Extension[], missingDependencies: array<string, string[]>, circularDependencies: string[]}
     *      'valid' points to an ordered array of \Flarum\Extension\Extension
     *      'missingDependencies' points to an associative array of extensions that could not be resolved due
     *          to missing dependencies, in the format extension id => array of missing or rejected required dependency IDs.
     *      'circularDependencies' points to an array of extensions ids of extensions
     *          that cannot be processed due to circular dependencies
     *
     * @internal
     */
    public static function resolveExtensionOrder(array $extensionList): array
    {
        $extensionIdMapping = [];

        // This is an implementation of Kahn's Algorithm (https://dl.acm.org/doi/10.1145/368996.369025)
        $extensionGraph = [];
        $output = [];
        $missingDependencies = []; // Extensions are invalid if they are missing dependencies, or have circular dependencies.
        $circularDependencies = [];
        $pendingQueue = [];
        $inDegreeCount = []; // How many extensions are dependent on a given extension?

        // Sort alphabetically by ID. This guarantees that any set of extensions will always be sorted the same way.
        // This makes boot order deterministic, and independent of enabled order.
        $extensionList = Arr::sort($extensionList, function ($ext) {
            return $ext->getId();
        });

        foreach ($extensionList as $extension) {
            $extensionIdMapping[$extension->getId()] = $extension;
        }

        // Remove invalid extensions before sorting, including their required dependents.
        do {
            $previousCount = count($extensionIdMapping);

            foreach ($extensionIdMapping as $id => $extension) {
                foreach ($extension->getExtensionDependencyIds() as $dependency) {
                    if (! array_key_exists($dependency, $extensionIdMapping)) {
                        unset($extensionIdMapping[$id]);
                        break;
                    }
                }
            }
        } while (count($extensionIdMapping) !== $previousCount);

        /** @var Extension $extension */
        foreach ($extensionList as $extension) {
            foreach ($extension->getExtensionDependencyIds() as $dependency) {
                if (! array_key_exists($dependency, $extensionIdMapping)) {
                    $missingDependencies[$extension->getId()][] = $dependency;
                }
            }

            if (array_key_exists($extension->getId(), $missingDependencies)) {
                continue;
            }

            $optionalDependencies = array_filter($extension->getOptionalDependencyIds(), function ($id) use ($extensionIdMapping): bool {
                return array_key_exists($id, $extensionIdMapping);
            });
            $extensionGraph[$extension->getId()] = array_merge($extension->getExtensionDependencyIds(), $optionalDependencies);

            foreach ($extensionGraph[$extension->getId()] as $dependency) {
                $inDegreeCount[$dependency] = array_key_exists($dependency, $inDegreeCount) ? $inDegreeCount[$dependency] + 1 : 1;
            }
        }

        foreach ($extensionIdMapping as $extension) {
            if (! array_key_exists($extension->getId(), $inDegreeCount)) {
                $inDegreeCount[$extension->getId()] = 0;
                $pendingQueue[] = $extension->getId();
            }
        }

        while ($pendingQueue !== []) {
            $activeNode = array_shift($pendingQueue);
            $output[] = $activeNode;

            foreach ($extensionGraph[$activeNode] as $dependency) {
                $inDegreeCount[$dependency] -= 1;

                if ($inDegreeCount[$dependency] === 0) {
                    $pendingQueue[] = $dependency;
                }
            }
        }

        $validExtensions = array_reverse(array_map(function ($extensionId) use ($extensionIdMapping) {
            return $extensionIdMapping[$extensionId];
        }, $output)); // Reversed as required by Kahn's algorithm.

        foreach ($inDegreeCount as $id => $count) {
            if ($count !== 0) {
                $circularDependencies[] = $id;
            }
        }

        return [
            'valid' => $validExtensions,
            'missingDependencies' => $missingDependencies,
            'circularDependencies' => $circularDependencies
        ];
    }

    protected function extensionFromJson(array $package, string $path): Extension
    {
        // Instantiates an Extension object using the package path and composer.json file.
        $extension = new Extension($path, $package);

        $version = Arr::get($package, 'version', '0.0');
        $version = is_string($version) ? $version : '0.0';

        // Per default all extensions are installed if they are registered in composer.
        $extension->setInstalled(true);
        $extension->setVersion($version);

        $normalizedVersion = Arr::get($package, 'version_normalized');
        $versionForDevCheck = is_string($normalizedVersion) && $normalizedVersion !== '' ? $normalizedVersion : $version;

        if (self::isDevVersion($versionForDevCheck)) {
            $extension->setCommit(self::extractCommit($package));
        }

        $packageName = Arr::get($package, 'name');

        // The flarum/abandoned-extensions list takes precedence over composer's abandoned field,
        // allowing us to flag extensions that haven't been marked on Packagist.
        $abandonedMap = AbandonedExtensionsFetcher::getCachedMap($this->config);
        if (isset($abandonedMap[$packageName])) {
            $replacement = Arr::get($abandonedMap[$packageName], 'replacement', true);
            $extension->setAbandoned($replacement);
        } else {
            // Set abandoned status if the package is marked as abandoned in composer.
            // The abandoned field can be either true (no replacement) or a string (replacement package name).
            $abandoned = Arr::get($package, 'abandoned');
            if (is_string($abandoned) && ! empty($abandoned)) {
                // Always set abandoned status if a replacement package is specified.
                $extension->setAbandoned($abandoned);
            } elseif ($abandoned === true) {
                // If abandoned is just true (no replacement), check the package source.
                // Packages from flarum.org/composer may have unreliable abandoned flags.
                $distUrl = Arr::get($package, 'dist.url', '');
                $isFromFlarumComposer = str_contains($distUrl, 'flarum.org/composer');

                // Only set abandoned if NOT from flarum.org/composer.
                if (! $isFromFlarumComposer) {
                    $extension->setAbandoned($abandoned);
                }
            }
        }

        return $extension;
    }

    protected static function isDevVersion(string $version): bool
    {
        $version = strtolower($version);

        return str_starts_with($version, 'dev-') || str_ends_with($version, '-dev');
    }

    /**
     * Resolve the commit SHA for the actual installation source, ignoring
     * `path` repositories (whose `dist.reference` can be a config hash or stale).
     */
    protected static function extractCommit(array $package): ?string
    {
        if (Arr::get($package, 'dist.type') === 'path') {
            return null;
        }

        $sourceRef = Extension::sanitizeCommit(Arr::get($package, 'source.reference'));

        if (Arr::get($package, 'installation-source') === 'source') {
            return $sourceRef;
        }

        return Extension::sanitizeCommit(Arr::get($package, 'dist.reference')) ?? $sourceRef;
    }

    protected function subExtensionConfsFromJson(array $package, string $packagePath): ?array
    {
        if (! ($subExtPaths = Arr::get($package, 'extra.flarum-subextensions', []))) {
            return null;
        }

        $subExtConfs = [];

        foreach ($subExtPaths as $subExtPath) {
            $subPackagePath = "$packagePath/$subExtPath";
            $conf = json_decode($this->filesystem->get("$subPackagePath/composer.json"), true);

            if (Arr::get($conf, 'type') === 'flarum-extension' && str_contains((string) Arr::get($conf, 'name', ''), '/')) {
                // Copy only version and commit rather than the parent's dist/source arrays,
                // whose URLs may contain credentials.
                if (! isset($conf['version']) && isset($package['version']) && is_string($package['version'])) {
                    $conf['version'] = $package['version'];
                }

                $parentRef = self::extractCommit($package);
                if ($parentRef !== null && ! Arr::has($conf, 'dist.reference') && ! Arr::has($conf, 'source.reference')) {
                    $conf['dist']['reference'] = $parentRef;
                }

                $subExtConfs[$subPackagePath] = $conf;
            }
        }

        return $subExtConfs;
    }
}
