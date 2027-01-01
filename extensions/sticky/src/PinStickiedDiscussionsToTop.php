<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Sticky;

use DateTime;
use DateTimeInterface;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Http\SlugManager;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\Filter\RefineFilterInterface;
use Flarum\Search\Filter\WindowFilterInterface;
use Flarum\Search\SearchCriteria;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Search\Filter\TagFilter;
use Flarum\Tags\Tag;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * The frontend places new activity by the same rules: keep
 * `js/src/forum/keepStickyOnTop.ts` in step with them.
 */
class PinStickiedDiscussionsToTop
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected SlugManager $slugManager,
        protected DiscussionResource $discussions
    ) {
    }

    public function __invoke(DatabaseSearchState $state, SearchCriteria $criteria): void
    {
        if (! $state->isFulltextSearch() && ($criteria->sortIsDefault || $this->sortIsTagDefault($state, $criteria))) {
            $query = $state->getQuery()->getQuery();

            // Tag pages always pin stickied discussions to the top.
            $filters = $this->filtersThatStopPinning($state);

            if ($count = count($filters)) {
                if ($count === 1 && $filters[0] instanceof TagFilter) {
                    $this->pinStickiedToTop($query);
                }

                return;
            }

            // The remainder of this method handles the All Discussions page only.

            // Admins can disable sticky pinning on this page entirely. When disabled,
            // stickied discussions appear at their natural last_posted_at position
            // and the only_sticky_unread_discussions setting becomes a no-op (the
            // distinction between read and unread sticky no longer matters).
            if (! $this->settings->get('flarum-sticky.pin_sticky_on_all_discussions', true)) {
                return;
            }

            // If unread-only floating is disabled, pin all stickied discussions to
            // the top regardless of read state.
            if (! $this->settings->get('flarum-sticky.only_sticky_unread_discussions')) {
                $this->pinStickiedToTop($query);

                return;
            }

            // Otherwise, only pin stickied discussions to the top if they are unread.
            $unionOrders = $this->unionOrders($query);

            if ($unionOrders === null) {
                $this->selectUnreadSticky($query, $state);
                array_unshift($query->orders, ['column' => 'is_unread_sticky', 'direction' => 'desc']);

                return;
            }

            // A union with the unread stickied discussions lets both halves use an index.
            // Both are limited, so each needs the order of the whole, down to the ID, to
            // return the right rows for the page.
            $direction = Arr::last($unionOrders)['direction'] ?? 'desc';
            $query->orderBy('discussions.id', $direction);

            $sticky = clone $query;
            $sticky->where('is_sticky', true);
            $this->whereUnread($sticky, $state);

            // The same for every row here, but inside a union PostgreSQL only walks
            // the (is_sticky, …) indexes in order when the order names it as well.
            array_unshift($sticky->orders, ['column' => 'discussions.is_sticky', 'direction' => $direction]);

            $this->selectUnreadSticky($sticky, $state);
            $this->selectUnreadSticky($query, $state);

            $query->union($sticky);

            $query->orderByDesc('is_unread_sticky');

            $query->unionOrders = array_merge($query->unionOrders ?? [], $unionOrders);
            $query->unionLimit = $query->limit;
            $query->unionOffset = $query->offset;

            // Past PHP_INT_MAX the sum turns into a float, which Laravel casts to a
            // negative LIMIT. No table holds PHP_INT_MAX rows, so clamping is exact.
            $offset = (int) $query->offset;
            $limit = (int) $query->limit;

            $query->limit = $sticky->limit = $offset > PHP_INT_MAX - $limit ? PHP_INT_MAX : $offset + $limit;
            $query->offset = null;
            $sticky->offset = null;
        }
    }

    /**
     * The query's orders in the only form a union takes: by the name of one of
     * its result columns. Null if one of them can't be put that way.
     */
    protected function unionOrders(Builder $query): ?array
    {
        $orders = [];

        foreach ($query->orders ?? [] as $order) {
            $column = $order['column'] ?? null;

            if (isset($order['type']) || ! is_string($column)) {
                return null;
            }

            $name = Str::after($column, "$query->from.");

            // Unqualified, a joined query's column may belong to a table the union doesn't select.
            if (Str::contains($name, ['.', '->']) || ($name === $column && $query->joins)) {
                return null;
            }

            $orders[] = ['column' => $name] + $order;
        }

        return $orders;
    }

    /**
     * The same test as `is_unread_sticky`, as conditions an index can serve.
     */
    protected function whereUnread(Builder $query, DatabaseSearchState $state): void
    {
        $query
            ->whereNotExists($this->readByActor($query, $state))
            ->where('discussions.last_posted_at', '>', $this->markedAllAsReadAt($state));
    }

    protected function readByActor(Builder $query, DatabaseSearchState $state): Builder
    {
        return $query->newQuery()
            ->selectRaw('1')
            ->from('discussion_user as sticky')
            ->whereColumn('sticky.discussion_id', 'discussions.id')
            ->where('sticky.user_id', '=', $state->getActor()->id)
            ->whereColumn('sticky.last_read_post_number', '>=', 'discussions.last_post_number');
    }

    protected function markedAllAsReadAt(DatabaseSearchState $state): DateTimeInterface|string
    {
        return $state->getActor()->marked_all_as_read_at ?: (new DateTime('@0'))->format('Y-m-d H:i:s');
    }

    protected function selectUnreadSticky(Builder $query, DatabaseSearchState $state): void
    {
        $read = $this->readByActor($query, $state);

        $isSticky = $query->getGrammar()->wrap('discussions.is_sticky');
        $lastPostedAt = $query->getGrammar()->wrap('discussions.last_posted_at');

        // Without the null check the flag can be null, which PostgreSQL orders above true.
        //
        // Add the bindings manually (rather than as the second
        // argument in orderByRaw) for now due to a bug in Laravel which
        // would add the bindings in the wrong order.
        $query->selectRaw("($isSticky and not exists ({$read->toSql()}) and $lastPostedAt is not null and $lastPostedAt > ?) as is_unread_sticky", array_merge($read->getBindings(), [$this->markedAllAsReadAt($state)]));
    }

    /**
     * Is a tag page listed in the order the tag opens with? A tag can name its
     * own default sort, which the page then asks for by name. That makes the
     * sort explicit, but it is still the order nobody chose.
     */
    protected function sortIsTagDefault(DatabaseSearchState $state, SearchCriteria $criteria): bool
    {
        $filters = $this->filtersThatStopPinning($state);
        $slug = $criteria->filters['tag'] ?? null;

        if (count($filters) !== 1 || ! $filters[0] instanceof TagFilter || ! is_string($slug) || str_contains($slug, ',')) {
            return false;
        }

        try {
            /** @var Tag $tag */
            $tag = $this->slugManager->forResource(Tag::class)->fromSlug($slug, $state->getActor());
        } catch (ModelNotFoundException) {
            return false;
        }

        if (! $tag->default_sort || ! ($sort = $this->discussions->sortMap()[$tag->default_sort] ?? null)) {
            return false;
        }

        // In the shape the API hands the searcher: `-createdAt` is ['createdAt' => 'desc'].
        $fields = [];

        foreach (explode(',', $sort) as $field) {
            $fields[ltrim($field, '-')] = str_starts_with($field, '-') ? 'desc' : 'asc';
        }

        return $fields === $criteria->sort;
    }

    /**
     * The active filters that make this a list without pinning, or a tag page.
     * Refine filters leave the list it was. Window filters count, unlike in
     * getListFilters(): Deck's activity check (lastPostedAfter) needs the
     * latest activity first.
     *
     * @return FilterInterface[]
     */
    protected function filtersThatStopPinning(DatabaseSearchState $state): array
    {
        return array_values(array_filter(
            $state->getActiveFilters(),
            fn (FilterInterface $filter): bool => ! $filter instanceof RefineFilterInterface || $filter instanceof WindowFilterInterface
        ));
    }

    /**
     * Pin all stickied discussions to the top of the query.
     * This is done by prepending an order clause to the query.
     */
    protected function pinStickiedToTop(Builder $query): void
    {
        if (! is_array($query->orders)) {
            $query->orders = [];
        }

        array_unshift($query->orders, ['column' => 'is_sticky', 'direction' => 'desc']);
    }
}
