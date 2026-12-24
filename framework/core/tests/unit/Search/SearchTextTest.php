<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Search;

use Flarum\Search\SearchText;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SearchTextTest extends TestCase
{
    #[Test]
    #[DataProvider('queries')]
    public function separates_phrases_from_words(string $query, string $words, array $phrases)
    {
        $text = new SearchText($query);

        $this->assertSame($words, $text->words);
        $this->assertSame($phrases, $text->phrases);
    }

    public static function queries(): array
    {
        return [
            'no quotes' => ['red apple', 'red apple', []],
            'only a phrase' => ['"red apple"', '', ['red apple']],
            'words around a phrase' => ['best "red apple" pie', 'best pie', ['red apple']],
            'several phrases' => ['"red apple" "green pear"', '', ['red apple', 'green pear']],
            'the same phrase twice' => ['"red apple" "red  apple"', '', ['red apple']],
            'curly quotes' => ['“red apple” pie', 'pie', ['red apple']],
            'low and high quotes' => ['„red apple“ pie', 'pie', ['red apple']],
            'guillemets' => ["«\u{a0}red apple\u{a0}» pie", 'pie', ['red apple']],
            'an unclosed quote' => ['"red apple', '"red apple', []],
            'an empty phrase' => ['""', '""', []],
            'an empty phrase next to words' => ['pie ""', 'pie ""', []],
            'inches' => ['a 12" and 14" pipe', 'a 12" and 14" pipe', []],
            'inches and a phrase' => ['a 12" and "red apple" pipe', 'a 12" and pipe', ['red apple']],
            'phrases without a space between' => ['"red apple""green pear"', '', ['red apple', 'green pear']],
            'a quoted gambit value' => ['author:"toby"', 'author:"toby"', []],
            'a quoted gambit value and a phrase' => ['author:"toby" best "red apple"', 'author:"toby" best', ['red apple']],
            'punctuation between phrases' => ['"red apple", "green pear"', '', ['red apple', 'green pear']],
            'the same phrase in other capitals' => ['"red apple" "Red Apple"', '', ['red apple']],
            'an empty phrase before another' => ['"" "red apple"', '', ['red apple']],
            'quotes inside words' => ['צה"ל ארה"ב', 'צה"ל ארה"ב', []],
            'quotes inside words and a phrase' => ['צה"ל "red apple"', 'צה"ל', ['red apple']],
            'invalid UTF-8' => ["\"red \xff\"", "\"red \xff\"", []],
        ];
    }

    #[Test]
    public function limits_how_many_parts_there_are()
    {
        $repeated = new SearchText(implode(' ', array_map(fn (int $i): string => "word$i \"red\"", range(1, 500))));

        $this->assertSame(['red'], $repeated->phrases);
        $this->assertLessThanOrEqual(SearchText::MAX_PHRASES + 1, count($repeated->segments));

        $different = new SearchText(implode(' ', array_map(fn (int $i): string => "\"phrase $i\"", range(1, 500))));

        $this->assertCount(SearchText::MAX_PHRASES, $different->phrases);
    }

    #[Test]
    public function gives_all_the_text_without_its_quotes()
    {
        $this->assertSame('best pie red apple', (new SearchText('best "red apple" pie'))->withoutQuotes());
    }
}
