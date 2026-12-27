<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Search;

use Flarum\Database\AbstractModel;
use Flarum\Foundation\ContainerUtil;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\Search\Filter\DescribesFilter;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Arr;

class SearchManager
{
    public function __construct(
        /** @var array<class-string<AbstractDriver>> */
        protected array $drivers,
        /** @var array<class-string<AbstractModel>, array<class-string<IndexerInterface>>> */
        protected array $indexers,
        protected SettingsRepositoryInterface $settings,
        protected Container $container
    ) {
    }

    public function driver(?string $name): AbstractDriver
    {
        $driver = Arr::first($this->drivers, fn ($driver): bool => $driver::name() === $name);

        if (! $driver) {
            return $this->driver(DatabaseSearchDriver::name());
        }

        return $this->container->make($driver);
    }

    public function driverFor(string $resourceClass): AbstractDriver
    {
        return $this->driver($this->settings->get("search_driver_$resourceClass"));
    }

    /**
     * @param class-string<AbstractModel> $resourceClass
     * @return array<class-string<IndexerInterface>>
     */
    public function indexers(string $resourceClass): array
    {
        return $this->indexers[$resourceClass] ?? [];
    }

    public function indexable(string $resourceClass): bool
    {
        return ! empty($this->indexers[$resourceClass]);
    }

    public function query(string $resourceClass, SearchCriteria $criteria): SearchResults
    {
        $driver = $this->driverFor($resourceClass);
        $defaultDriver = $this->driver(DatabaseSearchDriver::name());

        if ($criteria->isFulltext() || ! $defaultDriver->supports($resourceClass)) {
            return $driver->searcher($resourceClass)->search($criteria);
        }

        return $defaultDriver->searcher($resourceClass)->search($criteria);
    }

    /**
     * Whether the model supports fulltext search, and the filters described to the actor, by
     * filter key. There are none when the model is searched by another driver than the database:
     * `query()` sends filters combined with `q` to that driver, which may not support them.
     *
     * @param class-string<AbstractModel> $modelClass
     *
     * @return array{fulltext: bool, filters: array<string, array<string, mixed>>}
     */
    public function describeSearch(string $modelClass, User $actor): array
    {
        $driver = $this->driverFor($modelClass);

        if (! $driver instanceof DatabaseSearchDriver) {
            return ['fulltext' => $driver->supports($modelClass), 'filters' => []];
        }

        $searcher = $driver->supports($modelClass) ? $driver->searcher($modelClass) : null;

        if (! $searcher instanceof Database\AbstractSearcher) {
            return ['fulltext' => false, 'filters' => []];
        }

        return [
            'fulltext' => $searcher->getFilterManager()->getFulltext() !== null,
            'filters' => $this->describeFilters($searcher, $actor),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function describeFilters(Database\AbstractSearcher $searcher, User $actor): array
    {
        $registered = $this->container->make('flarum.search.filter_descriptions')[$searcher::class] ?? [];

        $described = [];

        foreach ($searcher->getFilterManager()->all() as $key => $filters) {
            $key = (string) $key;
            $description = null;

            if (isset($registered[$key])) {
                $description = $registered[$key];

                if (! is_array($description) || is_callable($description)) {
                    $description = ContainerUtil::wrapCallback($description, $this->container)($actor);
                }
            } else {
                foreach ($filters as $filter) {
                    if ($filter instanceof DescribesFilter) {
                        $description = $filter->describe($actor);

                        break;
                    }
                }
            }

            if ($description !== null) {
                $described[$key] = (array) $description;
            }
        }

        return $described;
    }

    public function searchable(string $resourceClass): bool
    {
        $driver = $this->driverFor($resourceClass);
        $defaultDriver = $this->driver(DatabaseSearchDriver::name());

        return $driver->supports($resourceClass) || $defaultDriver->supports($resourceClass);
    }
}
