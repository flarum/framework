<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Formatter;

use Flarum\Formatter\Formatter;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Repository;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use s9e\TextFormatter\Configurator;
use s9e\TextFormatter\Parser;

/**
 * Importing or saving many posts parses each one, and every parse fetched and
 * unserialized the whole cached formatter again, for a parser it already had.
 */
final class FormatterParserTest extends TestCase
{
    private Repository $cache;

    private int $reads = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // A store that hands back a fresh copy on every read, as the file and
        // Redis stores do.
        $this->cache = new Repository(new ArrayStore(serializesValues: true));

        $configurator = new Configurator;
        $configurator->BBCodes->addCustom('[greet]', '<b>hi</b>');

        $this->cache->forever('flarum.formatter', $configurator->finalize());

        $this->cache->setEventDispatcher($events = new Dispatcher);
        $events->listen(CacheHit::class, fn (): int => $this->reads++);
    }

    #[Test]
    public function parsing_reads_the_formatter_from_the_cache_once(): void
    {
        $formatter = new Formatter($this->cache, sys_get_temp_dir());

        foreach (range(1, 5) as $post) {
            $this->assertSame('<r><GREET>[greet]</GREET></r>', $formatter->parse('[greet]'));
        }

        $this->assertSame(1, $this->reads, 'Each parse read the whole formatter from the cache again.');
    }

    #[Test]
    public function each_parse_starts_from_the_parser_as_compiled(): void
    {
        $formatter = new Formatter($this->cache, sys_get_temp_dir());

        // A parsing callback may change the parser for the post it parses.
        $first = true;
        $leaked = null;
        $formatter->addParsingCallback(function (Parser $parser, mixed $context, string $text) use (&$first, &$leaked): string {
            if ($first) {
                $parser->disableTag('GREET');
                $parser->registeredVars['just_this_post'] = true;
                $first = false;
            } else {
                $leaked = isset($parser->registeredVars['just_this_post']);
            }

            return $text;
        });

        $this->assertSame('<t>[greet]</t>', $formatter->parse('[greet]'));
        $this->assertSame('<r><GREET>[greet]</GREET></r>', $formatter->parse('[greet]'), 'A tag disabled for one post stayed disabled for the next.');
        $this->assertFalse($leaked, 'A variable registered for one post carried over to the next.');
    }

    #[Test]
    public function flushing_makes_the_next_parse_read_the_formatter_again(): void
    {
        $formatter = new Formatter($this->cache, sys_get_temp_dir());
        $formatter->parse('[greet]');

        $bundle = $this->cache->get('flarum.formatter');
        $formatter->flush();
        $this->cache->forever('flarum.formatter', $bundle);
        $this->reads = 0;

        $formatter->parse('[greet]');

        $this->assertSame(1, $this->reads, 'A flushed formatter kept parsing with what it had before.');
    }
}
