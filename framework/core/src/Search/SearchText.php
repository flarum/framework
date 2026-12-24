<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Search;

class SearchText
{
    /**
     * Each phrase is a condition of its own, so a long query can't be let to
     * build an unbounded number of them. Those past the limit are words.
     */
    public const MAX_PHRASES = 8;

    /**
     * Straight, curly („low-high“ too) and angle quotes. Quotes after a colon
     * hold a gambit's value, one after a digit is a measurement (12") and a
     * straight one after a letter is part of the word, as in the Hebrew צה"ל:
     * the first three alternatives step over those.
     *
     * The frontend's `parseSearchText` follows the same rules.
     */
    protected const PHRASE = '/:["“”„‟][^"“”„‟]*["“”„‟]|[\p{N}:]["“”„‟«]|[\p{L}\p{M}]"|["“”„‟]([^"“”„‟]*)["“”„‟]|«([^«»]*)»/u';

    /**
     * The text outside quotes, or all of it when nothing is quoted.
     */
    public readonly string $words;

    /**
     * The runs of words outside quotes, which belong together.
     *
     * @var list<string>
     */
    public readonly array $segments;

    /**
     * What is in quotes, to be found exactly as written.
     *
     * @var list<string>
     */
    public readonly array $phrases;

    public function __construct(string $text)
    {
        $phrases = [];
        $found = 0;

        $outside = preg_replace_callback(static::PHRASE, function (array $match) use (&$phrases, &$found): string {
            $phrase = $this->collapseSpaces($match[2] ?? $match[1] ?? '');

            if ($phrase === '') {
                return $match[0];
            }

            // Repeats count too, since each splits the words around it.
            if (++$found > static::MAX_PHRASES) {
                return " $phrase ";
            }

            $phrases[mb_strtolower($phrase)] ??= $phrase;

            return "\0";
        }, $text);

        $this->phrases = array_values($phrases);

        // Punctuation between phrases isn't something to search for.
        $this->segments = $phrases ? array_values(array_filter(
            array_map($this->collapseSpaces(...), explode("\0", (string) $outside)),
            fn (string $segment): bool => preg_match('/[\p{L}\p{N}]/u', $segment) === 1
        )) : [$text];

        $this->words = implode(' ', $this->segments);
    }

    /**
     * All of the text, for ranking results by relevance.
     */
    public function withoutQuotes(): string
    {
        return implode(' ', [...$this->segments, ...$this->phrases]);
    }

    protected function collapseSpaces(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
