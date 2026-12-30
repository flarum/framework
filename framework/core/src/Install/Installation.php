<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Install;

use Flarum\Foundation\Config;
use Flarum\Foundation\Paths;
use Illuminate\Database\ConnectionInterface;

class Installation
{
    private ?string $configPath = null;
    private bool $debug = false;
    private BaseUrl $baseUrl;
    private array $customSettings = [];
    private ?array $enabledExtensions = null;
    private DatabaseConfig $dbConfig;
    private AdminUser $adminUser;
    private ?string $accessToken = null;
    private array $queueConfig = ['driver' => 'sync'];

    // A few instance variables to persist objects between steps.
    // Could also be local variables in build(), but this way
    // access in closures is easier. :)
    private ConnectionInterface $db;

    public function __construct(
        private readonly Paths $paths
    ) {
    }

    public function configPath(?string $path): self
    {
        $this->configPath = $path;

        return $this;
    }

    public function debugMode(bool $flag): self
    {
        $this->debug = $flag;

        return $this;
    }

    public function databaseConfig(DatabaseConfig $dbConfig): self
    {
        $this->dbConfig = $dbConfig;

        return $this;
    }

    public function baseUrl(BaseUrl $baseUrl): self
    {
        $this->baseUrl = $baseUrl;

        return $this;
    }

    public function settings(array $settings): self
    {
        $this->customSettings = $settings;

        return $this;
    }

    public function queueConfig(array $queue): self
    {
        $this->queueConfig = $queue;

        return $this;
    }

    public function extensions(?array $enabledExtensions): self
    {
        $this->enabledExtensions = $enabledExtensions;

        return $this;
    }

    public function adminUser(AdminUser $admin): self
    {
        $this->adminUser = $admin;

        return $this;
    }

    public function accessToken(#[\SensitiveParameter] string $token): self
    {
        $this->accessToken = $token;

        return $this;
    }

    public function prerequisites(): Prerequisite\PrerequisiteInterface
    {
        return new Prerequisite\Composite(
            new Prerequisite\PhpVersion('8.3.0'),
            new Prerequisite\PhpExtensions([
                'curl',
                'dom',
                'fileinfo',
                'gd',
                'mbstring',
                'openssl',
                'tokenizer',
                'zip',
            ]),
            // Only the chosen database's driver is needed, and that is checked
            // once it has been chosen.
            new Prerequisite\AnyPhpExtension(array_values(array_unique(DatabaseConfig::DRIVER_EXTENSIONS))),
            new Prerequisite\WritablePaths([
                $this->paths->base,
                $this->getAssetPath().'/*',
                $this->paths->storage,
            ])
        );
    }

    public function build(): Pipeline
    {
        $pipeline = new Pipeline;

        $this->dbConfig->prepare($this->paths);

        $pipeline->pipe(function (): Steps\ConnectToDatabase {
            return new Steps\ConnectToDatabase(
                $this->dbConfig,
                function ($connection): void {
                    $this->db = $connection;
                },
                $this->paths->base
            );
        });

        $pipeline->pipe(function (): Steps\StoreConfig {
            return new Steps\StoreConfig(
                $this->debug,
                $this->dbConfig,
                $this->baseUrl,
                $this->getConfigPath(),
                $this->queueConfig
            );
        });

        $pipeline->pipe(function (): Steps\RunMigrations {
            return new Steps\RunMigrations($this->db, $this->dbConfig, $this->getMigrationPath());
        });

        $pipeline->pipe(function (): Steps\WriteSettings {
            return new Steps\WriteSettings($this->db, $this->customSettings);
        });

        $pipeline->pipe(function (): Steps\CreateAdminUser {
            return new Steps\CreateAdminUser($this->db, $this->adminUser, $this->accessToken);
        });

        $pipeline->pipe(function (): Steps\PublishAssets {
            return new Steps\PublishAssets($this->paths->vendor, $this->getAssetPath());
        });

        $pipeline->pipe(function (): Steps\EnableBundledExtensions {
            return new Steps\EnableBundledExtensions(
                $this->db,
                $this->paths->vendor,
                $this->getAssetPath(),
                $this->enabledExtensions,
                $this->paths,
                new Config(require $this->getConfigPath())
            );
        });

        return $pipeline;
    }

    private function getConfigPath(): string
    {
        return $this->paths->base.'/'.($this->configPath ?? 'config.php');
    }

    private function getAssetPath(): string
    {
        return $this->paths->public.'/assets';
    }

    private function getMigrationPath(): string
    {
        return __DIR__.'/../../migrations';
    }
}
