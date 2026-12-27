<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Notification\Filter;

use Flarum\Notification\Notification;
use Flarum\Notification\NotificationRepository;
use Flarum\Search\Database\AbstractSearcher;
use Flarum\Search\Filter\FilterManager;
use Flarum\Search\SearchCriteria;
use Flarum\Search\SearchResults;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use ReflectionMethod;

/**
 * Grouping a user's whole history and checking its subjects' visibility costs
 * seconds once it runs to many thousands of rows. A page is read instead from
 * latestPerSubject(), checking visibility a batch at a time up to the page.
 */
class NotificationSearcher extends AbstractSearcher
{
    protected const MAX_BATCH = 1000;

    /**
     * Past this many rows, one pass of getQuery() costs less than more batches.
     */
    protected const SCAN_LIMIT = 10000;

    public function __construct(
        FilterManager $filters,
        array $mutators,
        protected NotificationRepository $notifications
    ) {
        parent::__construct($filters, $mutators);
    }

    public function getQuery(User $actor): Builder
    {
        return $this->notifications->query($actor);
    }

    public function search(SearchCriteria $criteria): SearchResults
    {
        if (! $criteria->limit || $criteria->offset >= static::SCAN_LIMIT - $criteria->limit || ! $this->listsDefaultQuery()) {
            return parent::search($criteria);
        }

        $actor = $criteria->actor;
        $candidates = $this->prepareQuery($criteria, $this->notifications->latestPerSubject($actor), 0, null);

        if (! $this->keepsItsShape($candidates)) {
            return parent::search($criteria);
        }

        $ids = $this->visibleIds($candidates, $actor, $criteria->offset, $criteria->limit + 1);

        if ($ids === null) {
            return parent::search($criteria);
        }

        $areMoreResults = count($ids) > $criteria->limit;
        $ids = array_slice($ids, 0, $criteria->limit);

        $results = $ids !== []
            ? $this->notifications->withUnreadCount($candidates->clone())->whereIntegerInRaw('notifications.id', $ids)->get()
            : new Collection();

        return new SearchResults(
            $results,
            $areMoreResults,
            fn () => $this->getTotalResults($this->prepareQuery($criteria, $this->getQuery($actor), 0, null))()
        );
    }

    /**
     * The ids of $count candidates whose subject the actor can see, after the
     * first $offset of them, in order; null once SCAN_LIMIT rows were not enough.
     *
     * @return list<int>|null
     */
    protected function visibleIds(Builder $candidates, User $actor, int $offset, int $count): ?array
    {
        $ids = [];
        $passed = 0;
        $scanned = 0;
        $last = null;
        $batch = min($offset + $count, static::MAX_BATCH);

        do {
            $query = $candidates->clone()->select('notifications.id', 'notifications.created_at')->take($batch);

            if ($last) {
                // The first condition is redundant, but lets the database start
                // the index scan there rather than filter from the newest row.
                $query->where('notifications.created_at', '<=', $last->created_at)
                    ->where(function (Builder $query) use ($last): void {
                        $query->where('notifications.created_at', '<', $last->created_at)
                            ->orWhere('notifications.id', '<', $last->id);
                    });
            }

            $rows = $query->toBase()->get();
            $scanned += $rows->count();
            $last = $rows->last();

            $shown = $rows->isEmpty() ? [] : array_flip(
                Notification::query()
                    ->whereIntegerInRaw('id', $rows->pluck('id')->all())
                    ->whereSubjectVisibleTo($actor)
                    ->toBase()
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all()
            );

            foreach ($rows as $row) {
                if (! isset($shown[(int) $row->id])) {
                    continue;
                }

                if ($passed < $offset) {
                    $passed++;
                } elseif (count($ids) < $count) {
                    $ids[] = (int) $row->id;
                }
            }

            $full = $rows->count() === $batch;
            $batch = min($batch * 2, static::MAX_BATCH);

            if ($full && count($ids) < $count && $scanned >= static::SCAN_LIMIT) {
                return null;
            }
        } while ($full && count($ids) < $count);

        return $ids;
    }

    /**
     * Whether pages list getQuery() as core defines it, which latestPerSubject()
     * stands in for.
     */
    protected function listsDefaultQuery(): bool
    {
        return (new ReflectionMethod($this, 'getQuery'))->getDeclaringClass()->getName() === self::class
            && (new ReflectionMethod($this->notifications, 'query'))->getDeclaringClass()->getName() === NotificationRepository::class;
    }

    /**
     * Whether filters and mutators left the query in latestPerSubject()'s order,
     * with no union or top-level OR that would escape its conditions.
     */
    protected function keepsItsShape(Builder $query): bool
    {
        $base = $query->getQuery();

        foreach ($base->wheres as $where) {
            if (strtolower($where['boolean'] ?? 'and') !== 'and') {
                return false;
            }
        }

        $orders = array_map(
            fn (array $order): array => [$order['column'] ?? null, strtolower($order['direction'] ?? '')],
            $base->orders ?? []
        );

        return empty($base->unions) && $orders === [
            ['notifications.created_at', 'desc'],
            ['notifications.id', 'desc'],
        ];
    }
}
