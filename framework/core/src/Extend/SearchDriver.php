<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extend;

use Flarum\Database\AbstractModel;
use Flarum\Extension\Extension;
use Flarum\Search\AbstractDriver;
use Flarum\Search\AbstractFulltextFilter;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchCriteria;
use Flarum\Search\SearcherInterface;
use Flarum\Search\SearchState;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Arr;

class SearchDriver implements ExtenderInterface
{
    private array $searchers = [];
    private array $fulltext = [];
    private array $filters = [];
    private array $mutators = [];
    private array $filterDescriptions = [];

    /**
     * @param class-string<AbstractDriver> $driverClass: The driver class you are modifying or adding.
     *                               This driver must extend \Flarum\Search\AbstractDriver.
     */
    public function __construct(
        private readonly string $driverClass
    ) {
    }

    /**
     * Add a filter to this searcher. Filters are used to filter search queries.
     *
     * @param class-string<AbstractModel> $modelClass : The class of the model subject to searching/filtering.
     *                              This model must extend \Flarum\Database\AbstractModel.
     * @param class-string<SearcherInterface> $searcherClass : The class of the Searcher for this model
     *                                This searcher must implement \Flarum\Search\SearcherInterface.
     *                                Or extend \Flarum\Search\Database\AbstractSearcher if using the default driver.
     */
    public function addSearcher(string $modelClass, string $searcherClass): self
    {
        $this->searchers[$modelClass] = $searcherClass;

        return $this;
    }

    /**
     * Add a filter to this searcher. Filters are used to filter search queries.
     *
     * @param class-string<SearcherInterface> $searcherClass : The class of the Searcher for this model
     *                                This searcher must implement \Flarum\Search\SearcherInterface.
     *                                Or extend \Flarum\Search\Database\AbstractSearcher if using the default driver.
     * @param class-string<FilterInterface> $filterClass: The ::class attribute of the filter you are adding.
     *                             This filter must implement \Flarum\Search\FilterInterface
     */
    public function addFilter(string $searcherClass, string $filterClass): self
    {
        $this->filters[$searcherClass][] = compact('filterClass');

        return $this;
    }

    /**
     * Replace a filter from this searcher. Filters are used to filter search queries.
     *
     * @param class-string<SearcherInterface> $searcherClass : The class of the Searcher for this model
     *                                 This searcher must implement \Flarum\Search\SearcherInterface.
     *                                 Or extend \Flarum\Search\Database\AbstractSearcher if using the default driver.
     * @param class-string<FilterInterface> $replaceFilterClass : The ::class attribute of the filter you are replacing.
     * @param class-string<FilterInterface> $filterClass : The ::class attribute of the filter you are adding.
     *                               This filter must implement \Flarum\Search\FilterInterface
     */
    public function replaceFilter(string $searcherClass, string $replaceFilterClass, string $filterClass): self
    {
        $this->filters[$searcherClass][] = [
            'replace' => $replaceFilterClass,
            'filterClass' => $filterClass,
        ];

        return $this;
    }

    /**
     * Set the full text filter for this searcher. The full text filter actually executes the search.
     *
     * @param class-string<SearcherInterface> $searcherClass : The class of the Searcher for this model
     *                                This searcher must implement \Flarum\Search\SearcherInterface.
     *                                Or extend \Flarum\Search\Database\AbstractSearcher if using the default driver.
     * @param class-string<AbstractFulltextFilter> $fulltextClass: The ::class attribute of the full test filter you are adding.
     *                             This filter must implement \Flarum\Search\FilterInterface
     */
    public function setFulltext(string $searcherClass, string $fulltextClass): self
    {
        $this->fulltext[$searcherClass] = $fulltextClass;

        return $this;
    }

    /**
     * Add a callback through which to run all search queries after filters have been applied.
     *
     * @param class-string<SearcherInterface> $searcherClass : The class of the Searcher for this model
     *                                This searcher must implement \Flarum\Search\SearcherInterface.
     *                                Or extend \Flarum\Search\Database\AbstractSearcher if using the default driver.
     * @param (callable(SearchState $search, SearchCriteria $criteria): void)|class-string $callback
     *
     * The callback can be a closure or an invokable class, and should accept:
     * - \Flarum\Search\SearchState $search
     * - \Flarum\Query\QueryCriteria $criteria
     *
     * The callback should return void.
     */
    public function addMutator(string $searcherClass, callable|string $callback): self
    {
        $this->mutators[$searcherClass][] = $callback;

        return $this;
    }

    /**
     * Describe a filter for the `resource-schemas` endpoint, including one of another extension.
     * This takes precedence over a filter's own \Flarum\Search\Filter\DescribesFilter::describe().
     *
     * @param class-string<SearcherInterface> $searcherClass : The class of the Searcher the filter is registered on.
     * @param string $filterKey : The filter key, as returned by FilterInterface::getFilterKey().
     * @param array<string, mixed>|(callable(\Flarum\User\User): (array<string, mixed>|null))|class-string $description
     *        In the shape that DescribesFilter::describe() returns. An array is shown to everyone who
     *        can list or create the resource; a callable can return null to hide the filter from the actor.
     *        A method is given as `[$object, 'method']`, or `[Foo::class, 'method']` when it is static;
     *        to have the container build the class, pass the name of an invokable class.
     */
    public function describeFilter(string $searcherClass, string $filterKey, array|callable|string $description): self
    {
        $this->filterDescriptions[$searcherClass][$filterKey] = $description;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend('flarum.search.filter_descriptions', function (array $oldDescriptions) {
            foreach ($this->filterDescriptions as $searcherClass => $descriptions) {
                $oldDescriptions[$searcherClass] = array_merge(
                    $oldDescriptions[$searcherClass] ?? [],
                    $descriptions
                );
            }

            return $oldDescriptions;
        });

        $container->extend('flarum.search.drivers', function (array $oldDrivers): array {
            $oldDrivers[$this->driverClass] = array_merge(
                $oldDrivers[$this->driverClass] ?? [],
                $this->searchers
            );

            return $oldDrivers;
        });

        $container->extend('flarum.search.fulltext', function (array $oldFulltextFilters): array {
            foreach ($this->fulltext as $searcherClass => $fulltextClass) {
                $oldFulltextFilters[$searcherClass] = $fulltextClass;
            }

            return $oldFulltextFilters;
        });

        $container->extend('flarum.search.filters', function (array $oldFilters): array {
            foreach ($this->filters as $searcherClass => $filters) {
                // Start by removing any filters that will be replaced.
                $oldFilters[$searcherClass] = array_filter(
                    $oldFilters[$searcherClass] ?? [],
                    function ($filter) use ($filters): bool {
                        return ! in_array($filter, Arr::pluck($filters, 'replace'));
                    }
                );

                // Add the new filters.
                $oldFilters[$searcherClass] = array_merge(
                    $oldFilters[$searcherClass],
                    Arr::pluck($filters, 'filterClass')
                );
            }

            return $oldFilters;
        });

        $container->extend('flarum.search.mutators', function (array $oldMutators): array {
            foreach ($this->mutators as $searcherClass => $mutators) {
                $oldMutators[$searcherClass] = array_merge(
                    $oldMutators[$searcherClass] ?? [],
                    $mutators
                );
            }

            return $oldMutators;
        });
    }
}
