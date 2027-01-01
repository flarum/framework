<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Admin\Content;

use Flarum\Api\Resource\AbstractResource;
use Flarum\Database\AbstractModel;
use Flarum\Extension\ExtensionManager;
use Flarum\Extension\SecurityAdvisoriesFetcher;
use Flarum\Forum\Branding\OpenAsApp;
use Flarum\Forum\Branding\PhoneHeaderLogo;
use Flarum\Forum\Branding\ThemeImages;
use Flarum\Foundation\ApplicationInfoProvider;
use Flarum\Foundation\Config;
use Flarum\Foundation\FontAwesome;
use Flarum\Foundation\MaintenanceMode;
use Flarum\Frontend\Document;
use Flarum\Group\Permission;
use Flarum\Http\AccessToken;
use Flarum\Http\SessionConfig;
use Flarum\Queue\DatabaseQueueStatsProvider;
use Flarum\Queue\WorkerHeartbeat;
use Flarum\Search\AbstractDriver;
use Flarum\Search\SearcherInterface;
use Flarum\Settings\Event\Deserializing;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface as Request;

class AdminPayload
{
    /**
     * Seconds a due job may wait on the database queue before the admin panel
     * warns. A healthy queue has a worker within a minute or so.
     */
    protected const QUEUE_BACKLOG_AGE = 300;

    /**
     * The names of the queues currently paused on the active connection —
     * powers the dashboard warning and the Advanced page toggle, regardless
     * of the queue backend in use.
     *
     * @return string[]
     */
    protected function pausedQueues(): array
    {
        /** @var \Flarum\Queue\QueueFactory $factory */
        $factory = $this->container->make(\Illuminate\Contracts\Queue\Factory::class);

        /** @var \Illuminate\Contracts\Queue\Queue $queue */
        $queue = $this->container->make(\Illuminate\Contracts\Queue\Queue::class);

        return $factory->pausedQueues((string) $queue->getConnectionName());
    }

    /**
     * @param string[] $pausedQueues
     * @return array{age: int, queue: string}|null
     */
    protected function queueBacklog(string $driver, array $pausedQueues): ?array
    {
        if ($driver !== 'database' || in_array('*', $pausedQueues, true)) {
            return null;
        }

        return $this->container->make(DatabaseQueueStatsProvider::class)->waitingSince(static::QUEUE_BACKLOG_AGE, $pausedQueues);
    }

    /**
     * The sort options each resource offers, keyed by resource type.
     *
     * The forum already receives this, as it is what the sort dropdown is built
     * from and how `?sort=newest` in a URL becomes `-createdAt` for the API. The
     * admin side needs the same list wherever it offers sorting as a setting,
     * and assembling one in JavaScript would mean a second copy that silently
     * omits whatever sorts extensions have added.
     *
     * Only aliased sorts appear: a sort without one is perfectly usable through
     * the API, but has no name to put in front of an administrator. Resources
     * with nothing to offer are left out rather than published empty.
     *
     * @return array<string, array<string, string>>
     */
    protected function sortMaps(): array
    {
        $maps = [];

        foreach ($this->container->make('flarum.api.resources') as $resourceClass) {
            $resource = $this->container->make($resourceClass);

            // Sorting is a listing concern, so anything that cannot be listed —
            // the forum resource, for one — has no sorts to offer.
            if (! $resource instanceof AbstractResource) {
                continue;
            }

            if ($map = $resource->sortMap()) {
                $maps[$resource->type()] = $map;
            }
        }

        return $maps;
    }

    public function __construct(
        protected Container $container,
        protected SettingsRepositoryInterface $settings,
        protected ExtensionManager $extensions,
        protected ConnectionInterface $db,
        protected Dispatcher $events,
        protected Config $config,
        protected ApplicationInfoProvider $appInfo,
        protected MaintenanceMode $maintenance,
        protected FontAwesome $fontAwesome,
        protected SessionConfig $sessionConfig
    ) {
    }

    /**
     * The token types whose lifetime an administrator may change, with the
     * lifetime each currently has.
     *
     * Built from the registry rather than a fixed list, so a type added by an
     * extension is offered alongside the ones core ships.
     *
     * @return array<array{type: string, lifetime: int}>
     */
    protected function accessTokenLifetimes(): array
    {
        $types = [];

        foreach (AccessToken::getModels() as $type => $model) {
            if (! $model::hasConfigurableLifetime()) {
                continue;
            }

            $types[] = [
                'type' => $type,
                'lifetime' => $model::lifetime(),
            ];
        }

        return $types;
    }

    public function __invoke(Document $document, Request $request): void
    {
        $settings = $this->settings->all();
        $settings['extensions_enabled'] = json_encode($this->extensions->getEnabled());

        $this->events->dispatch(
            new Deserializing($settings)
        );

        $document->payload['settings'] = $settings;
        $document->payload['permissions'] = Permission::map();
        $document->payload['themeImages'] = (object) $this->container->make(ThemeImages::class)->owners();
        $document->payload['themePhoneHeaderLogo'] = $this->container->make(PhoneHeaderLogo::class)->forced();
        $document->payload['themeOpenAsApp'] = $this->container->make(OpenAsApp::class)->forced();
        $extensions = $this->extensions->getExtensions()->toArray();

        // Allow a stored override (e.g. written by a future scheduled Packagist check) to supplement
        // or correct the abandoned status derived from installed.json at Composer install time.
        // Format: JSON object mapping extension ID → false|true|"replacement/package"
        // A future scheduler task can write to this settings key without touching core parsing logic.
        $abandonedOverrides = json_decode($this->settings->get('flarum.abandoned_overrides', '{}'), true) ?? [];
        foreach ($abandonedOverrides as $id => $status) {
            if (isset($extensions[$id])) {
                $extensions[$id]['abandoned'] = $status;
            }
        }

        $document->payload['extensions'] = $extensions;
        $document->payload['installedPackages'] = $this->extensions->getInstalledPackageNames();
        $document->payload['securityAdvisories'] = $this->container->make(SecurityAdvisoriesFetcher::class)->current();

        $document->payload['displayNameDrivers'] = array_keys($this->container->make('flarum.user.display_name.supported_drivers'));
        $document->payload['avatarDrivers'] = array_keys($this->container->make('flarum.user.avatar.supported_drivers'));
        $document->payload['slugDrivers'] = array_map(array_keys(...), $this->container->make('flarum.http.slugDrivers'));
        $document->payload['searchDrivers'] = $this->getSearchDrivers();
        $document->payload['sortMaps'] = $this->sortMaps();

        $document->payload['phpVersion'] = $this->appInfo->identifyPHPVersion();
        $document->payload['dbDriver'] = $this->appInfo->identifyDatabaseDriver();
        $document->payload['dbVersion'] = $this->appInfo->identifyDatabaseVersion();
        $document->payload['dbDriverMismatch'] = $this->appInfo->identifyDatabaseDriverMismatch();
        $document->payload['dbVersionStatus'] = $this->appInfo->identifyDatabaseVersionStatus();
        $document->payload['dbOptions'] = $this->appInfo->identifyDatabaseOptions();
        $document->payload['debugEnabled'] = Arr::get($this->config, 'debug');

        $document->payload['schedulerState'] = $schedulerState = $this->appInfo->getSchedulerState();
        $document->payload['schedulerStatus'] = $this->appInfo->getSchedulerStatus($schedulerState);
        $document->payload['queueDriver'] = $this->appInfo->identifyQueueDriver();
        $document->payload['pausedQueues'] = $pausedQueues = $this->pausedQueues();
        $document->payload['queueBacklog'] = $this->queueBacklog($document->payload['queueDriver'], $pausedQueues);
        $document->payload['queueWorkerActive'] = $this->container->make(WorkerHeartbeat::class)->isActive();
        $document->payload['knownQueues'] = $this->container->make('flarum.queue.queues');
        $document->payload['sessionDriver'] = $this->appInfo->identifySessionDriver(true);
        $document->payload['imageDriver'] = $this->appInfo->identifyImageDriver();

        /**
         * Used in the admin user list. Implemented as this as it matches the API in flarum/statistics.
         * If flarum/statistics ext is enabled, it will override this data with its own stats.
         *
         * This allows the front-end code to be simpler and use one single source of truth to pull the
         * total user count from.
         */
        $document->payload['modelStatistics'] = [
            'users' => [
                'total' => User::query()->count()
            ]
        ];

        $document->payload['maintenanceByConfig'] = $this->maintenance->configOverride();
        $document->payload['safeModeExtensions'] = $this->maintenance->safeModeExtensions();
        $document->payload['safeModeExtensionsConfig'] = $this->config->safeModeExtensions();

        $document->payload['announcementsDisabled'] = (bool) $this->config['flarum_announcements.disabled'];
        $document->payload['streamingWarningDisabled'] = (bool) $this->config['streaming_warning.disabled'];

        $document->payload['sessionByConfig'] = $this->sessionConfig->configOverride();
        $document->payload['sessionLifetime'] = $this->sessionConfig->lifetime();
        $document->payload['sessionCookieExpiresOnClose'] = $this->sessionConfig->cookieExpiresOnClose();
        $document->payload['accessTokenLifetimes'] = $this->accessTokenLifetimes();

        $document->payload['fontawesomeByConfig'] = $this->fontAwesome->configOverride();

        // If FontAwesome is configured via config.php, pass the actual config values to frontend
        if ($this->fontAwesome->configOverride()) {
            $document->payload['fontawesomeConfig'] = [
                'source' => $this->fontAwesome->source(),
                'cdn_url' => $this->fontAwesome->cdnUrl(),
                'kit_url' => $this->fontAwesome->kitUrl(),
            ];
        }
    }

    protected function getSearchDrivers(): array
    {
        $searchDriversPerModel = [];

        foreach ($this->container->make('flarum.search.drivers') as $driverClass => $searcherClasses) {
            /** @var array<class-string<AbstractModel>, class-string<SearcherInterface>> $searcherClasses */
            foreach ($searcherClasses as $modelClass => $searcherClass) {
                /** @var class-string<AbstractDriver> $driverClass */
                $searchDriversPerModel[$modelClass][] = $driverClass::name();
            }
        }

        return $searchDriversPerModel;
    }
}
