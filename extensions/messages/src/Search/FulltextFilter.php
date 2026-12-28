<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Search;

use Flarum\Messages\DialogMessage;
use Flarum\Search\AbstractFulltextFilter;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Database\MatchesSearchText;
use Flarum\Search\SearchState;
use Flarum\Search\SearchText;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Searches private messages by what they say, the way core searches posts:
 * the database's own fulltext search where it has one, ranked by relevance,
 * and a substring match on SQLite or in CJK mode. Which messages can be found
 * at all is decided by the searcher, which only sees the actor's conversations.
 *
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
        // What members wrote: a notice's content is its data, a new name say.
        $state->getQuery()->where('dialog_messages.type', DialogMessage::COMMENT);

        // A deleted message's words are its author's alone to find.
        $actorId = $state->getActor()->id;
        $state->getQuery()->where(function (Builder $query) use ($actorId): void {
            $query->whereNull('dialog_messages.hidden_at')->orWhere('dialog_messages.user_id', $actorId);
        });

        if ($this->settings->get('search_cjk_mode')) {
            $this->like($state, $value);

            return;
        }

        match ($state->getQuery()->getConnection()->getDriverName()) {
            'mysql', 'mariadb' => $this->mysql($state, $value),
            'pgsql' => $this->pgsql($state, $value),
            'sqlite' => $this->like($state, $value),
            default => throw new RuntimeException('Unsupported database driver: '.$state->getQuery()->getConnection()->getDriverName()),
        };
    }

    protected function like(DatabaseSearchState $state, string $value): void
    {
        $this->whereLikeText($state->getQuery(), 'dialog_messages.content', new SearchText($value), markup: true);
    }

    protected function mysql(DatabaseSearchState $state, string $value): void
    {
        $query = $state->getQuery();
        $text = new SearchText($value);

        $this->whereMysqlText($query, 'dialog_messages.content', $text, markup: true);

        $match = 'MATCH('.$query->getGrammar()->wrap('dialog_messages.content').') AGAINST (?)';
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

        $this->wherePgsqlText($query, 'dialog_messages.content', $text, $searchConfig, markup: true);

        $matchScore = 'ts_rank(to_tsvector(?::regconfig, '.$query->getGrammar()->wrap('dialog_messages.content').'), plainto_tsquery(?::regconfig, ?))';
        $matchBindings = [$searchConfig, $searchConfig, $text->withoutQuotes()];

        $state->setDefaultSort(function (Builder $query) use ($matchBindings, $matchScore): void {
            $query->orderByRaw($matchScore.' desc', $matchBindings);
        });
    }
}
