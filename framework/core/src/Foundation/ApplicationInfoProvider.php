<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Foundation;

use Carbon\Carbon;
use Flarum\Database\DatabaseRequirements;
use Flarum\Locale\Translator;
use Flarum\Queue\RoutingQueue;
use Flarum\User\SessionManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use InvalidArgumentException;
use SessionHandlerInterface;

class ApplicationInfoProvider
{
    public function __construct(
        protected CacheRepository $cache,
        protected Translator $translator,
        protected Schedule $schedule,
        protected ConnectionInterface $db,
        protected Config $config,
        protected SessionManager $session,
        protected SessionHandlerInterface $sessionHandler,
        protected Queue $queue,
        protected ImageManager $imageManager
    ) {
    }

    public function scheduledTasksRegistered(): bool
    {
        return count($this->schedule->events()) > 0;
    }

    /**
     * @return 'active'|'inactive'|'never-run'
     */
    public function getSchedulerState(): string
    {
        $lastRun = $this->cache->get('flarum:schedule:last_run');

        if (! $lastRun) {
            return 'never-run';
        }

        // If the schedule has not run in the last 5 minutes, mark it as inactive.
        return Carbon::parse($lastRun) > Carbon::now()->subMinutes(5) ? 'active' : 'inactive';
    }

    public function getSchedulerStatus(?string $state = null): string
    {
        return $this->translator->trans('core.admin.dashboard.status.scheduler.'.($state ?? $this->getSchedulerState()));
    }

    public function identifyQueueDriver(): string
    {
        // The connection is wrapped in a RoutingQueue so pushes can be routed by
        // job class; the driver underneath is what identifies the queue backend.
        $queue = $this->queue instanceof RoutingQueue
            ? $this->queue->getDriver()
            : $this->queue;
        // Get class name
        $queue = $queue::class;
        // Drop the namespace
        $queue = Str::afterLast($queue, '\\');
        // Lowercase the class name
        $queue = strtolower($queue);
        // Drop everything like queue SyncQueue, RedisQueue
        $queue = str_replace('queue', '', $queue);

        return $queue;
    }

    public function identifyDatabaseVersion(): string
    {
        // Cache for 24 hours since the database version rarely changes
        return $this->cache->remember('flarum:db_version', 86400, function () {
            return match ($this->config['database.driver']) {
                // Strip distribution suffix (e.g. "10.11.14-MariaDB-0+deb12u2" → "10.11.14")
                'mysql', 'mariadb' => Str::before($this->db->selectOne('select version() as version')->version, '-'),
                // SHOW server_version returns a clean version (e.g. "15.3"), unlike SELECT version() which includes platform info
                'pgsql' => Str::before($this->db->selectOne('show server_version')->server_version, ' '),
                'sqlite' => $this->db->selectOne('select sqlite_version() as version')->version,
                default => 'Unknown',
            };
        });
    }

    public function identifyImageDriver(): string
    {
        return $this->imageManager->driver()->id();
    }

    public function identifyDatabaseDriver(): string
    {
        return match ($this->config['database.driver']) {
            'mysql' => 'MySQL',
            'mariadb' => 'MariaDB',
            'pgsql' => 'PostgreSQL',
            'sqlite' => 'SQLite',
            default => $this->config['database.driver'],
        };
    }

    /**
     * Detect when the configured database driver does not match the server
     * actually being used.
     *
     * The common case is configuring the 'mysql' driver while connecting to a
     * MariaDB server (or vice versa). Because Illuminate uses a distinct
     * connection class and query grammar per driver, this mismatch can cause
     * subtle, hard-to-diagnose query bugs.
     *
     * Returns the driver that *should* be configured, or null when the
     * configured driver matches the server (or detection does not apply, e.g.
     * for pgsql/sqlite which cannot be confused for one another).
     */
    public function identifyDatabaseDriverMismatch(): ?string
    {
        $configured = $this->config['database.driver'];

        // Only MySQL and MariaDB can be mistaken for one another.
        if (! in_array($configured, ['mysql', 'mariadb'], true)) {
            return null;
        }

        $isMariaDb = $this->cache->remember('flarum:db_is_mariadb', 86400, function () {
            // MariaDB always reports "MariaDB" in its version string; MySQL never does.
            return Str::contains($this->db->selectOne('select version() as version')->version, 'MariaDB');
        });

        $actual = $isMariaDb ? 'mariadb' : 'mysql';

        return $actual === $configured ? null : $actual;
    }

    /**
     * Assess the running database version against Flarum's minimum and
     * recommended tiers.
     *
     * MySQL, MariaDB and PostgreSQL each carry a two-tier requirement; SQLite
     * (which only has a hard floor enforced at install time) returns null. The
     * returned array mirrors what the admin frontend needs to render a warning
     * consistent with the driver-mismatch alert.
     *
     * @return array{status: string, server: string, version: string, recommended: string}|null
     */
    public function identifyDatabaseVersionStatus(): ?array
    {
        $tuple = match ($this->config['database.driver']) {
            'mysql', 'mariadb' => $this->mysqlFamilyVersionTuple(),
            'pgsql' => $this->pgsqlVersionTuple(),
            default => null,
        };

        if ($tuple === null || $tuple['version'] === null) {
            return null;
        }

        return [
            'status' => DatabaseRequirements::compare($tuple['version'], $tuple['minimum'], $tuple['recommended']),
            'server' => $tuple['server'],
            'version' => $tuple['version'],
            'recommended' => $tuple['recommended'],
        ];
    }

    /**
     * @return array{server: string, version: ?string, minimum: string, recommended: string}
     */
    private function mysqlFamilyVersionTuple(): array
    {
        // Cache for 24 hours since the database version rarely changes. This is
        // the unmodified VERSION() string (unlike flarum:db_version, which is
        // trimmed for display) so we can correctly parse MariaDB's legacy
        // "5.5.5-" compatibility prefix before comparing.
        $raw = $this->cache->remember('flarum:db_version_raw', 86400, function () {
            return $this->db->selectOne('select version() as version')->version;
        });

        $isMariaDb = DatabaseRequirements::isMariaDb($raw);
        $tiers = DatabaseRequirements::mysqlFamilyTiers($isMariaDb);

        return [
            'server' => $isMariaDb ? 'MariaDB' : 'MySQL',
            'version' => DatabaseRequirements::normaliseVersion($raw, $isMariaDb),
            'minimum' => $tiers['minimum'],
            'recommended' => $tiers['recommended'],
        ];
    }

    /**
     * @return array{server: string, version: ?string, minimum: string, recommended: string}
     */
    private function pgsqlVersionTuple(): array
    {
        // SHOW server_version returns a clean version (e.g. "15.3"), unlike
        // SELECT version() which includes platform info.
        $version = $this->cache->remember('flarum:db_version_pgsql', 86400, function () {
            return Str::before($this->db->selectOne('show server_version')->server_version, ' ');
        });

        return [
            'server' => 'PostgreSQL',
            'version' => DatabaseRequirements::normaliseVersion($version, false),
            'minimum' => DatabaseRequirements::PGSQL_MINIMUM,
            'recommended' => DatabaseRequirements::PGSQL_RECOMMENDED,
        ];
    }

    public function identifyDatabaseOptions(): array
    {
        if ($this->config['database.driver'] === 'pgsql') {
            return [
                'search_configurations' => collect($this->db->select('SELECT * FROM pg_ts_config'))
                    ->pluck('cfgname')
                    ->mapWithKeys(fn (string $cfgname): array => [$cfgname => $cfgname])
                    ->toArray(),
            ];
        }

        return [];
    }

    /**
     * Reports on the session driver in use based on three scenarios:
     *  1. If the configured session driver is valid and in use, it will be returned.
     *  2. If the configured session driver is invalid, fallback to the default one and mention it.
     *  3. If the actual used driver (i.e `session.handler`) is different from the current one (configured or default), mention it.
     */
    public function identifySessionDriver(bool $forWeb = false): string
    {
        /*
         * Get the configured driver and fallback to the default one.
         */
        $defaultDriver = $this->session->getDefaultDriver();
        $configuredDriver = Arr::get($this->config, 'session.driver', $defaultDriver);
        $driver = $configuredDriver;

        try {
            // Try to get the configured driver instance.
            // Driver instances are created on demand.
            $this->session->driver($configuredDriver);
        } catch (InvalidArgumentException) {
            // An exception is thrown if the configured driver is not a valid driver.
            // So we fallback to the default driver.
            $driver = $defaultDriver;
        }

        /*
         * Get actual driver name from its class name.
         * And compare that to the current configured driver.
         */
        // Get class name
        $handlerName = $this->sessionHandler::class;
        // Drop the namespace
        $handlerName = Str::afterLast($handlerName, '\\');
        // Lowercase the class name
        $handlerName = strtolower($handlerName);
        // Drop everything like sessionhandler FileSessionHandler, DatabaseSessionHandler ..etc
        $handlerName = str_replace('sessionhandler', '', $handlerName);

        if ($driver !== $handlerName) {
            return $forWeb ? $handlerName : "$handlerName <comment>(Code override. Configured to <options=bold,underscore>$configuredDriver</>)</comment>";
        }

        if ($driver !== $configuredDriver) {
            return $forWeb ? $driver : "$driver <comment>(Fallback default driver. Configured to invalid driver <options=bold,underscore>$configuredDriver</>)</comment>";
        }

        return $driver;
    }

    public function identifyPHPVersion(): string
    {
        return PHP_VERSION;
    }
}
