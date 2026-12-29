<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User\Search;

use Flarum\Search\Database\AbstractSearcher;
use Flarum\Search\SearchCriteria;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;

class UserSearcher extends AbstractSearcher
{
    public function getQuery(User $actor): Builder
    {
        return User::whereVisibleTo($actor)->select('users.*');
    }

    /**
     * Matching text anywhere in a name reads every name, which an index can
     * answer without the full rows as long as only ids are selected.
     */
    protected function getResults(Builder $query, SearchCriteria $criteria): Collection
    {
        if (($criteria->filters['q'] ?? '') === '' || ! $this->selectsOnlyUsers($query)) {
            return parent::getResults($query, $criteria);
        }

        $model = $query->getModel();
        $key = $model->getQualifiedKeyName();
        $ids = $this->withoutIndexedSort($query->clone()->select($key)->toBase())->pluck($key);

        // The first query applied the scopes already.
        $users = $model->newQueryWithoutScopes()
            ->setEagerLoads($query->getEagerLoads())
            ->findMany($ids)
            ->keyBy($model->getKeyName());

        return $query->applyAfterQueryCallbacks(
            $model->newCollection($ids->map(fn ($id) => $users->get($id))->filter()->values()->all())
        );
    }

    /**
     * MySQL and MariaDB can't tell how few names a text matches. To save sorting,
     * they read the users in the order of the sort's index until the page is full,
     * which for a rare text looks up every user one by one. No index has the order
     * of an expression, so sorting by one keeps the search to a single scan.
     */
    protected function withoutIndexedSort(QueryBuilder $query): QueryBuilder
    {
        foreach ($query->orders ?? [] as $i => $order) {
            if (is_string($order['column'] ?? null) && $order['column'] !== 'users.id') {
                $query->orders[$i]['column'] = new Expression('COALESCE('.$query->getGrammar()->wrap($order['column']).', NULL)');
            }
        }

        return $query;
    }

    /**
     * An extension's mutator may select columns of its own, or rewrite the query
     * into one whose rows can't be found again by id. With a join, sorts that name
     * a bare column only resolve while the columns of the users are selected.
     */
    protected function selectsOnlyUsers(Builder $query): bool
    {
        $base = $query->getQuery();

        return $base->columns === ['users.*']
            && $base->from === $query->getModel()->getTable()
            && $base->limit !== null
            && ! $base->joins
            && ! $base->unions
            && ! $base->groups
            && ! $base->havings
            && ! $base->distinct;
    }
}
