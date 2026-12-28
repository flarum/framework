<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Post\Filter;

use Flarum\Search\AbstractFulltextFilter;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Database\MatchesSearchText;
use Flarum\Search\SearchState;
use Flarum\Search\SearchText;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * @extends AbstractFulltextFilter<DatabaseSearchState>
 */
class FulltextFilter extends AbstractFulltextFilter
{
    use MatchesSearchText;

    public function __construct(
        protected SettingsRepositoryInterface $settings
    ) {
    }

    public function search(SearchState $state, string $value): void
    {
        if ($this->settings->get('search_cjk_mode')) {
            $this->like($state, $value);

            return;
        }

        match ($state->getQuery()->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => $this->mysql($state, $value),
            'pgsql' => $this->pgsql($state, $value),
            'sqlite' => $this->sqlite($state, $value),
            default => throw new RuntimeException('Unsupported database driver: '.$state->getQuery()->getConnection()->getDriverName()),
        };
    }

    protected function sqlite(DatabaseSearchState $state, string $value): void
    {
        $this->like($state, $value);
    }

    protected function like(DatabaseSearchState $state, string $value): void
    {
        $this->whereLikeText($state->getQuery(), 'posts.content', new SearchText($value), markup: true);
    }

    protected function mysql(DatabaseSearchState $state, string $value): void
    {
        $query = $state->getQuery();
        $text = new SearchText($value);

        $this->whereMysqlText($query, 'posts.content', $text, markup: true);

        $match = 'MATCH('.$query->getGrammar()->wrap('posts.content').') AGAINST (?)';
        $words = $this->onlyWords($text->withoutQuotes());

        $state->setDefaultSort(function (Builder $query) use ($words, $match): void {
            $query->orderByRaw($match.' desc', [$words]);
        });
    }

    protected function pgsql(DatabaseSearchState $state, string $value): void
    {
        $searchConfig = $this->settings->get('pgsql_search_configuration');

        $query = $state->getQuery();
        $text = new SearchText($value);

        $this->wherePgsqlText($query, 'posts.content', $text, $searchConfig, markup: true);

        $matchScore = 'ts_rank(to_tsvector(?::regconfig, '.$query->getGrammar()->wrap('posts.content').'), plainto_tsquery(?::regconfig, ?))';
        $matchBindings = [$searchConfig, $searchConfig, $text->withoutQuotes()];

        $state->setDefaultSort(function (Builder $query) use ($matchBindings, $matchScore): void {
            $query->orderByRaw($matchScore.' desc', $matchBindings);
        });
    }
}
