<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Search;

use Flarum\Search\Filter\RangeValue;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class RangeValueTest extends TestCase
{
    public static function values(): array
    {
        return [
            'closed' => ['2024-01-01..2024-12-31', ['2024-01-01', '2024-12-31']],
            'open end' => ['2024-01-01..', ['2024-01-01', null]],
            'open start' => ['..2024-12-31', [null, '2024-12-31']],
            'single value' => ['2024-02-29', ['2024-02-29', '2024-02-29']],
            'whitespace' => [' 2024-01-01 .. 2024-01-02 ', ['2024-01-01', '2024-01-02']],
            'both sides empty' => ['..', null],
            'impossible date' => ['2023-02-29..', null],
            'datetime' => ['2024-01-01T00:00..', null],
            'numbers' => ['-1.5..10', ['-1.5', '10'], 'number'],
            'not a number' => ['a..b', null, 'number'],
            'infinite number' => ['1e999..', null, 'number'],
        ];
    }

    #[Test]
    #[DataProvider('values')]
    public function parses_ranges(string $value, ?array $expected, string $kind = 'date')
    {
        $this->assertSame($expected, RangeValue::parse($value, $kind));
    }
}
