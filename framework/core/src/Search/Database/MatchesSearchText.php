<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Search\Database;

use Flarum\Search\SearchText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use s9e\TextFormatter\Utils;

/**
 * Finds the rows whose text matches a search. Phrases are narrowed down with
 * the database's fulltext index and then compared literally, because fulltext
 * phrase matching alone isn't exact: InnoDB lets any word stand in for a common
 * one ("of the people"), and PostgreSQL drops common words and matches other
 * forms of the rest.
 *
 * `$markup` says that the column holds formatted content, which is stored as
 * XML, rather than plain text.
 */
trait MatchesSearchText
{
    protected function whereLikeText(Builder|QueryBuilder $query, string $column, SearchText $text, bool $markup = false): void
    {
        foreach ($text->segments as $segment) {
            $this->whereContains($query, $column, $segment);
        }

        foreach ($text->phrases as $phrase) {
            $this->whereContains($query, $column, $phrase, $markup);
        }
    }

    /**
     * Unquoted words match in boolean mode, where any one of them is enough.
     */
    protected function whereMysqlText(Builder|QueryBuilder $query, string $column, SearchText $text, bool $markup = false): void
    {
        $match = 'MATCH('.$query->getGrammar()->wrap($column).') AGAINST (? IN BOOLEAN MODE)';

        $query->whereRaw($match, [$this->mysqlBooleanQuery($text, $markup)]);

        foreach ($text->phrases as $phrase) {
            $this->whereContains($query, $column, $phrase, $markup);
        }
    }

    protected function wherePgsqlText(Builder|QueryBuilder $query, string $column, SearchText $text, string $searchConfig, bool $markup = false): void
    {
        $vector = 'to_tsvector(?::regconfig, '.$query->getGrammar()->wrap($column).')';
        $matchesWords = "$vector @@ plainto_tsquery(?::regconfig, ?)";
        $hasNoWords = 'numnode(plainto_tsquery(?::regconfig, ?)) = 0';

        if (! $text->phrases) {
            $query->whereRaw($matchesWords, [$searchConfig, $searchConfig, $text->words]);

            return;
        }

        if ($text->words !== '') {
            $query->whereRaw("($hasNoWords OR $matchesWords)", [$searchConfig, $text->words, $searchConfig, $searchConfig, $text->words]);
        }

        foreach ($text->phrases as $phrase) {
            // A phrase of only common words can't use the index, so it reads
            // every row. One or two would match most of them, and find nothing.
            if (count(explode(' ', trim($this->onlyWords($phrase)))) >= 3) {
                $query->whereRaw("($hasNoWords OR $matchesWords)", [$searchConfig, $phrase, $searchConfig, $searchConfig, $phrase]);
            } else {
                $query->whereRaw($matchesWords, [$searchConfig, $searchConfig, $phrase]);
            }

            $this->whereContains($query, $column, $phrase, $markup);

            // The simple configuration keeps common words and exact word forms,
            // so it is what makes words match whole.
            $query->whereRaw("$vector @@ phraseto_tsquery(?::regconfig, ?)", ['simple', 'simple', $phrase]);
        }
    }

    protected function mysqlBooleanQuery(SearchText $text, bool $markup = false): string
    {
        $query = $this->onlyWords($text->words);

        foreach ($text->phrases as $phrase) {
            // The index has the content as it is stored, so "&" is the word "amp".
            $phrase = $markup ? $this->encodeMarkup($phrase) : $phrase;

            // InnoDB refuses phrases of more than 128 words. The start of a long
            // one narrows the results down enough to compare the rest literally.
            $words = array_slice(explode(' ', trim($this->onlyWords($phrase))), 0, 20);

            if ($words !== ['']) {
                $query .= ' +"'.implode(' ', $words).'"';
            }
        }

        return $query;
    }

    /**
     * Replaces all non-word characters with spaces, which would otherwise act as
     * boolean mode operators: https://dev.mysql.com/doc/refman/8.4/en/fulltext-boolean.html.
     */
    protected function onlyWords(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}\p{M}_]+/u', ' ', $text);
    }

    protected function whereContains(Builder|QueryBuilder $query, string $column, string $text, bool $markup = false): void
    {
        $text = $markup ? $this->encodeMarkup($text) : $text;

        $query->whereLike($column, '%'.addcslashes($text, '\\%_').'%');
    }

    protected function encodeMarkup(string $text): string
    {
        return Utils::encodeUnicodeSupplementaryCharacters(htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }
}
