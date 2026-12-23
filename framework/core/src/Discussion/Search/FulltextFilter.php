<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Discussion\Search;

use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Search\AbstractFulltextFilter;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Database\MatchesSearchText;
use Flarum\Search\SearchState;
use Flarum\Search\SearchText;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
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
        // Fulltext tokenisers can't segment CJK, so substring queries only work
        // via a LIKE match (as SQLite always does).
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
        $text = new SearchText($value);
        $query = $state->getQuery();
        $grammar = $query->getGrammar();

        $matchingComments = function (QueryBuilder $query) use ($state, $text): QueryBuilder {
            return $query
                ->from('posts')
                ->whereColumn('posts.discussion_id', 'discussions.id')
                ->where('posts.type', 'comment')
                ->where(fn (QueryBuilder $query) => $this->whereLikeText($query, 'posts.content', $text, markup: true))
                ->whereIn('posts.id', Post::whereVisibleTo($state->getActor())->select('posts.id')->toBase());
        };

        // Keep parity with the fulltext drivers so the mostRelevantPost include
        // still resolves: the earliest matching comment, falling back to the
        // discussion's first post when only the title matched.
        $coalesce = 'coalesce(min('.$grammar->wrap('posts.id').'), '.$grammar->wrap('discussions.first_post_id').')';

        $query
            ->selectSub(function (QueryBuilder $query) use ($matchingComments, $coalesce): void {
                $matchingComments($query)->selectRaw($coalesce);
            }, 'most_relevant_post_id')
            ->where(function (Builder $query) use ($text, $matchingComments): void {
                $query->where(fn (Builder $query) => $this->whereLikeText($query, 'discussions.title', $text))
                    ->orWhereExists(function (QueryBuilder $query) use ($matchingComments): void {
                        $matchingComments($query)->selectRaw('1');
                    });
            });

        $state->setDefaultSort(fn (Builder $query) => $query->orderByDesc('discussions.last_posted_at'));
    }

    protected function mysql(DatabaseSearchState $state, string $value): void
    {
        $query = $state->getQuery();

        $text = new SearchText($value);
        $words = $this->onlyWords($text->withoutQuotes());

        $grammar = $query->getGrammar();

        $match = 'MATCH('.$grammar->wrap('posts.content').') AGAINST (?)';
        $matchTitle = 'MATCH('.$grammar->wrap('discussions.title').') AGAINST (?)';
        $mostRelevantPostId = 'SUBSTRING_INDEX(GROUP_CONCAT('.$grammar->wrap('posts.id').' ORDER BY '.$match.' DESC, '.$grammar->wrap('posts.number').'), \',\', 1) as most_relevant_post_id';

        $discussionSubquery = Discussion::select('id')
            ->selectRaw('NULL as score')
            ->selectRaw('first_post_id as most_relevant_post_id')
            ->when(
                $text->phrases,
                fn (Builder $query) => $this->whereMysqlText($query, 'discussions.title', $text),
                fn (Builder $query) => $query->whereRaw($matchTitle, [$words])
            );

        // Construct a subquery to fetch discussions which contain relevant
        // posts. Retrieve the collective relevance of each discussion's posts,
        // which we will use later in the order by clause, and also retrieve
        // the ID of the most relevant post.
        $subquery = Post::whereVisibleTo($state->getActor())
            ->select('posts.discussion_id')
            ->selectRaw("SUM($match) as score", [$words])
            ->selectRaw($mostRelevantPostId, [$words])
            ->where('posts.type', 'comment')
            ->tap(fn (Builder $query) => $this->whereMysqlText($query, 'posts.content', $text, markup: true))
            ->groupBy('posts.discussion_id')
            ->union($discussionSubquery);

        // Join the subquery into the main search query and scope results to
        // discussions that have a relevant title or that contain relevant posts.
        $query
            ->addSelect('posts_ft.most_relevant_post_id')
            ->join(
                new Expression('('.$subquery->toSql().') '.$grammar->wrapTable('posts_ft')),
                'posts_ft.discussion_id',
                '=',
                'discussions.id'
            )
            ->groupBy('discussions.id')
            ->addBinding($subquery->getBindings(), 'join');

        $state->setDefaultSort(function (Builder $query) use ($words, $matchTitle): void {
            $query->orderByRaw("$matchTitle desc", [$words]);
            $query->orderBy('posts_ft.score', 'desc');
        });
    }

    protected function pgsql(DatabaseSearchState $state, string $value): void
    {
        $searchConfig = $this->settings->get('pgsql_search_configuration');
        $text = new SearchText($value);

        $query = $state->getQuery();

        $grammar = $query->getGrammar();

        $matchScore = 'ts_rank(to_tsvector(?::regconfig, '.$grammar->wrap('posts.content').'), plainto_tsquery(?::regconfig, ?))';
        $matchTitleScore = 'ts_rank(to_tsvector(?::regconfig, '.$grammar->wrap('discussions.title').'), plainto_tsquery(?::regconfig, ?))';
        $mostRelevantPostId = 'CAST(SPLIT_PART(STRING_AGG(CAST('.$grammar->wrap('posts.id')." AS VARCHAR), ',' ORDER BY ".$matchScore.' DESC, '.$grammar->wrap('posts.number')."), ',', 1) AS INTEGER) as most_relevant_post_id";

        $matchBindings = [$searchConfig, $searchConfig, $text->withoutQuotes()];

        $discussionSubquery = Discussion::select('id')
            ->selectRaw('NULL as score')
            ->selectRaw('first_post_id as most_relevant_post_id')
            ->tap(fn (Builder $query) => $this->wherePgsqlText($query, 'discussions.title', $text, $searchConfig));

        // Construct a subquery to fetch discussions which contain relevant
        // posts. Retrieve the collective relevance of each discussion's posts,
        // which we will use later in the order by clause, and also retrieve
        // the ID of the most relevant post.
        $subquery = Post::whereVisibleTo($state->getActor())
            ->select('posts.discussion_id')
            ->selectRaw("SUM($matchScore) as score", $matchBindings)
            ->selectRaw($mostRelevantPostId, $matchBindings)
            ->where('posts.type', 'comment')
            ->tap(fn (Builder $query) => $this->wherePgsqlText($query, 'posts.content', $text, $searchConfig, markup: true))
            ->groupBy('posts.discussion_id')
            ->union($discussionSubquery);

        // Join the subquery into the main search query and scope results to
        // discussions that have a relevant title or that contain relevant posts.
        $query
            ->distinct('discussions.id')
            ->addSelect('posts_ft.most_relevant_post_id')
            ->addSelect('posts_ft.score')
            ->join(
                new Expression('('.$subquery->toSql().') '.$grammar->wrapTable('posts_ft')),
                'posts_ft.discussion_id',
                '=',
                'discussions.id'
            )
            ->addBinding($subquery->getBindings(), 'join')
            ->orderBy('discussions.id');

        $state->setQuery(
            $query
                ->getModel()
                ->newQuery()
                ->select('*')
                ->fromSub($query, 'discussions')
        );

        $state->setDefaultSort(function (Builder $query) use ($matchBindings, $matchTitleScore): void {
            $query->orderByRaw("$matchTitleScore desc", $matchBindings);
            $query->orderBy('discussions.score', 'desc');
        });
    }
}
