<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Foundation\Console;

use Composer\InstalledVersions;
use Flarum\Console\AbstractCommand;
use Flarum\Database\DatabaseRequirements;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\Application;
use Flarum\Foundation\ApplicationInfoProvider;
use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableStyle;

class InfoCommand extends AbstractCommand
{
    public function __construct(
        protected ExtensionManager $extensions,
        protected Config $config,
        protected SettingsRepositoryInterface $settings,
        protected ConnectionInterface $db,
        protected ApplicationInfoProvider $appInfo
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('info')
            ->setDescription("Gather information about Flarum's core and installed extensions and libraries");
    }

    protected function fire(): int
    {
        $coreVersion = $this->findPackageVersion(__DIR__.'/../../../', Application::VERSION);
        $this->output->writeln("<info>Flarum core:</info> $coreVersion");

        $cliPhpVersion = $this->appInfo->identifyPHPVersion();
        $webPhpVersion = $this->detectWebServerPhpVersion();

        if ($webPhpVersion) {
            if ($webPhpVersion !== $cliPhpVersion) {
                $this->output->writeln("<info>PHP version:</info> <error>CLI: {$cliPhpVersion}, Web: {$webPhpVersion} (MISMATCH - versions should match!)</error>");
            } else {
                $this->output->writeln("<info>PHP version:</info> CLI: {$cliPhpVersion}, Web: {$webPhpVersion}");
            }
        } else {
            $this->output->writeln("<info>PHP version:</info> CLI: {$cliPhpVersion}, Web: unable to detect");
        }

        $cliMemoryLimit = ini_get('memory_limit');
        $webMemoryLimit = $this->detectWebServerMemoryLimit();

        if ($webMemoryLimit) {
            $this->output->writeln("<info>PHP memory limit:</info> CLI: {$cliMemoryLimit}, Web: {$webMemoryLimit}");
        } else {
            $this->output->writeln("<info>PHP memory limit:</info> CLI: {$cliMemoryLimit}, Web: unable to detect");
        }

        $dbMismatch = $this->appInfo->identifyDatabaseDriverMismatch();
        $dbVersionStatus = $this->appInfo->identifyDatabaseVersionStatus();
        $dbLine = '<info>'.$this->appInfo->identifyDatabaseDriver().' version:</info> '.$this->appInfo->identifyDatabaseVersion();

        if ($dbMismatch) {
            $dbLine .= " <error>(driver mismatch — config.php is set to '{$this->config['database.driver']}', but the server is {$dbMismatch})</error>";
        }

        // A booted Flarum is always at or above the hard minimum, so only the
        // recommended-version nudge is meaningful here.
        if ($dbVersionStatus && $dbVersionStatus['status'] === DatabaseRequirements::BELOW_RECOMMENDED) {
            $dbLine .= " <comment>(below the recommended {$dbVersionStatus['server']} {$dbVersionStatus['recommended']})</comment>";
        }

        $this->output->writeln($dbLine);

        $phpExtensions = implode(', ', get_loaded_extensions());
        $this->output->writeln("<info>Loaded extensions:</info> $phpExtensions");

        $this->getExtensionTable()->render();
        $this->renderLibraries();

        $this->output->writeln('<info>Base URL:</info> '.$this->config->url());
        $this->output->writeln('<info>Installation path:</info> '.getcwd());
        $this->output->writeln('<info>Queue driver:</info> '.$this->appInfo->identifyQueueDriver());
        $this->output->writeln('<info>Session driver:</info> '.$this->appInfo->identifySessionDriver());
        $this->output->writeln('<info>Image driver:</info> '.$this->appInfo->identifyImageDriver());

        if ($this->appInfo->scheduledTasksRegistered()) {
            $this->output->writeln('<info>Scheduler status:</info> '.$this->appInfo->getSchedulerStatus());
        }

        $this->output->writeln('<info>Mail driver:</info> '.$this->settings->get('mail_driver', 'unknown'));
        $this->output->writeln('<info>Debug mode:</info> '.($this->config->inDebugMode() ? '<error>ON</error>' : 'off'));

        if ($this->config->inDebugMode()) {
            $this->output->writeln('');
            $this->error(
                "Don't forget to turn off debug mode! It should never be turned on in a production system."
            );
        }

        if ($dbMismatch) {
            $this->output->writeln('');
            $this->error(
                "Your database driver is misconfigured! config.php is set to '{$this->config['database.driver']}', but the server is actually {$dbMismatch}. ".
                "Set 'driver' => '{$dbMismatch}' in the 'database' section of config.php to avoid subtle query bugs."
            );
        }

        return Command::SUCCESS;
    }

    protected function renderLibraries(): void
    {
        $libraries = array_unique(InstalledVersions::getInstalledPackagesByType('flarum-library'));
        sort($libraries, SORT_STRING);

        $rows = [];
        foreach ($libraries as $package) {
            if (InstalledVersions::isInstalled($package, includeDevRequirements: false)) {
                $rows[] = [$package, InstalledVersions::getPrettyVersion($package)];
            }
        }

        if ($rows !== []) {
            (new Table($this->output))
                ->setHeaders([['Flarum Libraries'], ['Package', 'Version']])
                ->setStyle((new TableStyle)->setCellHeaderFormat('<info>%s</info>'))
                ->setRows($rows)
                ->render();
        }
    }

    private function getExtensionTable(): Table
    {
        $table = (new Table($this->output))
            ->setHeaders([
                ['Flarum Extensions'],
                ['ID', 'Version', 'Commit', 'Notes']
            ])->setStyle(
                (new TableStyle)->setCellHeaderFormat('<info>%s</info>')
            );

        foreach ($this->extensions->getEnabledExtensions() as $extension) {
            $abandoned = $extension->getAbandoned();
            $commit = $this->findPackageVersion($extension->getPath()) ?? $extension->getCommit();
            $notesText = '';

            if ($abandoned) {
                // Package is abandoned, show replacement info or deprecation notice
                if (is_string($abandoned)) {
                    // Replacement exists - highlight in red (more urgent)
                    $notesText = "Replaced by {$abandoned}";
                    $table->addRow([
                        "<error>{$extension->getId()}</error>",
                        "<error>{$extension->getVersion()}</error>",
                        "<error>{$commit}</error>",
                        "<error>{$notesText}</error>"
                    ]);
                } else {
                    // Just deprecated - highlight in yellow (warning)
                    $notesText = 'Deprecated';
                    $table->addRow([
                        "<comment>{$extension->getId()}</comment>",
                        "<comment>{$extension->getVersion()}</comment>",
                        "<comment>{$commit}</comment>",
                        "<comment>{$notesText}</comment>"
                    ]);
                }
            } else {
                $table->addRow([
                    $extension->getId(),
                    $extension->getVersion(),
                    $commit,
                    $notesText
                ]);
            }
        }

        return $table;
    }

    /**
     * Try to detect a package's exact version.
     *
     * If the package seems to be a Git version, we extract the currently
     * checked out commit using the command line.
     */
    private function findPackageVersion(string $path, ?string $fallback = null): ?string
    {
        // Guard `exec` in case it is disabled on the host (see
        // detectWebServerPhpVersion()); fall back to the known version.
        if (function_exists('exec') && file_exists("$path/.git")) {
            $cwd = getcwd();
            chdir($path);

            $output = [];
            $status = null;
            exec('git rev-parse HEAD 2>&1', $output, $status);

            chdir($cwd);

            if ($status === 0) {
                return isset($fallback) ? "$fallback ($output[0])" : $output[0];
            }
        }

        return $fallback;
    }

    /**
     * Try to detect the web server's PHP version.
     * This is a best-effort attempt and may not work in all environments.
     */
    private function detectWebServerPhpVersion(): ?string
    {
        // `exec` may be listed in the host's `disable_functions` (common on
        // shared hosting). Calling it would fatal, so degrade to "unable to
        // detect" instead. function_exists() returns false for a disabled
        // function, so this guard is sufficient.
        if (! function_exists('exec')) {
            return null;
        }

        // Try common PHP binary paths for web servers
        $possiblePhpBinaries = [
            '/usr/bin/php-fpm'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
            '/usr/sbin/php-fpm'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
            '/usr/local/bin/php',
            '/usr/bin/php',
        ];

        foreach ($possiblePhpBinaries as $phpBinary) {
            if (file_exists($phpBinary) && is_executable($phpBinary)) {
                $output = [];
                $status = null;
                exec("$phpBinary -v 2>&1 | head -n 1", $output, $status);

                if ($status === 0 && ! empty($output[0])) {
                    // Extract version from output like "PHP 8.3.1 (fpm-fcgi) ..."
                    if (preg_match('/PHP\s+([\d.]+)/', $output[0], $matches)) {
                        return $matches[1];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Files that may declare the web SAPI's `memory_limit`, in priority order.
     *
     * @return string[]
     */
    protected function webServerMemoryLimitFiles(): array
    {
        $phpVersion = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

        return [
            // Docker PHP paths (most common for containerized setups)
            '/usr/local/etc/php/php.ini',
            '/usr/local/etc/php/conf.d/memory.ini',
            // Common PHP-FPM pool paths
            "/etc/php/{$phpVersion}/fpm/pool.d/www.conf",
            "/etc/php{$phpVersion}/fpm/pool.d/www.conf",
            '/etc/php-fpm.d/www.conf',
            '/usr/local/etc/php-fpm.d/www.conf',
            // Common php.ini paths for web
            "/etc/php/{$phpVersion}/fpm/php.ini",
            "/etc/php{$phpVersion}/fpm/php.ini",
            '/etc/php.ini',
        ];
    }

    /**
     * conf.d directories whose INI files may override the web SAPI's
     * `memory_limit`.
     *
     * @return string[]
     */
    protected function webServerMemoryLimitConfDirs(): array
    {
        $phpVersion = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

        return [
            '/usr/local/etc/php/conf.d',
            "/etc/php/{$phpVersion}/fpm/conf.d",
            "/etc/php{$phpVersion}/fpm/conf.d",
        ];
    }

    /**
     * Try to detect the web server's PHP memory limit.
     * This is a best-effort attempt and may not work in all environments.
     */
    protected function detectWebServerMemoryLimit(): ?string
    {
        foreach ($this->webServerMemoryLimitFiles() as $path) {
            if (file_exists($path) && is_readable($path)) {
                $content = file_get_contents($path);

                // Look for memory_limit setting
                if (preg_match('/^\s*memory_limit\s*=\s*(.+?)\s*$/m', $content, $matches)) {
                    return trim($matches[1]);
                }

                // For FPM pool configs, also check php_admin_value
                if (preg_match('/^\s*php_admin_value\[memory_limit\]\s*=\s*(.+?)\s*$/m', $content, $matches)) {
                    return trim($matches[1]);
                }
            }
        }

        // Also scan the conf.d directories for any INI file that sets
        // memory_limit. Debian and Ubuntu put per-SAPI overrides under
        // /etc/php/{version}/fpm/conf.d/, which none of the paths above cover —
        // so without this the base php.ini value is reported and every override
        // there is missed.
        foreach ($this->webServerMemoryLimitConfDirs() as $confDir) {
            if (! is_dir($confDir) || ! is_readable($confDir)) {
                continue;
            }

            $iniFiles = glob($confDir.'/*.ini');

            if (! $iniFiles) {
                continue;
            }

            // Later files win, mirroring how PHP loads conf.d in name order, so
            // keep the last match rather than returning the first.
            $found = null;

            foreach ($iniFiles as $iniFile) {
                if (is_readable($iniFile)) {
                    $content = file_get_contents($iniFile);
                    if (preg_match('/^\s*memory_limit\s*=\s*(.+?)\s*$/m', $content, $matches)) {
                        $found = trim($matches[1]);
                    }
                }
            }

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }
}
