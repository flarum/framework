<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Database\SQLite;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar as BaseGrammar;

class SQLiteGrammar extends BaseGrammar
{
    /**
     * SQLite has no default LIKE escape character; backslash is MySQL's and
     * PostgreSQL's. char(92) is a backslash that toRawSql() won't read as an
     * escaped quote.
     */
    protected function whereLike(Builder $query, $where): string
    {
        if ($where['caseSensitive']) {
            return parent::whereLike($query, $where);
        }

        $column = $this->wrap($where['column']);
        $value = $this->parameter($where['value']);
        $operator = $where['not'] ? 'not like' : 'like';

        // SQLite's LIKE already ignores the case of ASCII letters, and folding every row in PHP is slow.
        if (is_string($where['value']) && ! $this->hasNonAsciiCase($where['value'])) {
            return "$column $operator $value escape char(92)";
        }

        $fold = SQLiteConnection::CASEFOLD_FUNCTION;

        return "$fold($column) $operator $fold($value) escape char(92)";
    }

    /**
     * Whether the pattern has letters beyond ASCII that have case, as Latin,
     * Greek and Cyrillic do and Chinese, Japanese and Arabic don't.
     */
    protected function hasNonAsciiCase(string $pattern): bool
    {
        $nonAscii = (string) preg_replace('/[\x00-\x7F]+/', '', $pattern);

        return $nonAscii !== ''
            && (mb_strtolower($nonAscii, 'UTF-8') !== $nonAscii || mb_strtoupper($nonAscii, 'UTF-8') !== $nonAscii);
    }
}
