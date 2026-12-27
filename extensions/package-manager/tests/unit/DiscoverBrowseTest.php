<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Discover\AbandonedList;
use Flarum\ExtensionManager\Discover\Cache;
use Flarum\ExtensionManager\Discover\Packagist;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Testing\FakeHttp;
use PHPUnit\Framework\TestCase;

/**
 * The rule these protect: an empty query means BROWSE, never "return
 * nothing".
 *
 * Showing what can be installed the moment the tab opens is the right
 * behaviour: somebody opening a tab called "Find extensions"
 * is asking what exists, not to guess a search term first. The first version of
 * this refused an empty query and left the tab blank, which made a catalogue
 * behave like a command line and read, reasonably, as broken.
 */
final class DiscoverBrowseTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-browse-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    /**
     * @param array<string,array{q?:string,tags?:list<string>,type?:string}> $categories
     * @return array{0: Packagist, 1: \ArrayObject<int,string>}
     *
     * An ArrayObject rather than an array, because a by-reference local would be
     * copied on return and the recorded URLs would always come back empty.
     */
    private function packagist(string $body, array $categories = Packagist::CATEGORIES): array
    {
        $urls = new \ArrayObject();

        $p = new Packagist(EnglishTranslator::make(), new Cache($this->dir), FakeHttp::client(function (string $url) use ($urls, $body): string {
            $urls->append($url);

            return $body;
        }), new AbandonedList(), $categories);

        return [$p, $urls];
    }

    private function body(int $count, bool $next = false): string
    {
        $results = [];

        for ($i = 0; $i < $count; $i++) {
            $results[] = ['name' => "acme/pkg$i", 'description' => 'x', 'downloads' => 100 - $i];
        }

        return json_encode(['results' => $results, 'total' => 2306] + ($next ? ['next' => 'https://packagist.org/...'] : []));
    }

    public function test_an_empty_query_asks_packagist_for_everything(): void
    {
        [$p, $urls] = $this->packagist($this->body(12));

        $found = $p->search('');

        $this->assertCount(12, $found['results']);
        $this->assertStringContainsString('type=flarum-extension', $urls[0] ?? '');
        $this->assertStringNotContainsString('&q=', $urls[0] ?? '', 'an empty q would narrow it to nothing');
    }

    public function test_a_replacement_catalogue_inherits_the_default_category_types(): void
    {
        $catalogue = new class extends Packagist {
            public function __construct()
            {
            }
        };

        $this->assertSame('flarum-library', $catalogue->packageType('library'));
        $this->assertSame('flarum-extension', $catalogue->packageType(''));
    }

    public function test_the_libraries_category_searches_for_flarum_libraries(): void
    {
        [$p, $urls] = $this->packagist($this->body(3));

        $p->search('redis', 12, 2, 'library');

        $this->assertStringContainsString('type=flarum-library', $urls[0] ?? '');
        $this->assertStringContainsString('&page=2&q=redis', $urls[0] ?? '');
    }

    public function test_a_query_narrows_it(): void
    {
        [$p, $urls] = $this->packagist($this->body(3));

        $p->search('upload');

        $this->assertStringContainsString('q=upload', $urls[0] ?? '');
    }

    public function test_there_is_more_when_packagist_says_so(): void
    {
        // Browsing 2306 extensions twelve at a time needs to know when to stop
        // offering, and Packagist says so by handing back a next-page URL.
        [$withNext] = $this->packagist($this->body(12, true));
        $this->assertTrue($withNext->search('')['more']);

        [$without] = $this->packagist($this->body(4, false));
        $this->assertFalse($without->search('')['more']);
    }

    public function test_paging_asks_for_the_page_it_was_given(): void
    {
        [$p, $urls] = $this->packagist($this->body(12, true));

        $p->search('', 12, 3);

        $this->assertStringContainsString('page=3', $urls[0] ?? '');
    }

    public function test_a_category_narrows_the_search_the_way_packagist_can(): void
    {
        [$p, $urls] = $this->packagist($this->body(3));

        $p->search('', 12, 1, 'widget');
        $p->search('dark', 12, 1, 'theme');
        $p->search('', 12, 1, 'language');

        $this->assertStringContainsString('&tags[]=widget&tags[]=widgets', urldecode($urls[0] ?? ''));
        $this->assertStringNotContainsString('&q=', $urls[0] ?? '');
        // Themes are found by the word, alongside whatever was typed.
        $this->assertStringContainsString('q=dark%20theme', $urls[1] ?? '');
        $this->assertStringContainsString('&tags[]=locale&tags[]=language', urldecode($urls[2] ?? ''));
    }

    public function test_a_category_another_extension_added_narrows_it_too(): void
    {
        [$p, $urls] = $this->packagist($this->body(3), ['acme-chat' => ['q' => 'chat', 'tags' => ['realtime', 'messages'], 'type' => 'flarum-library']]);

        $p->search('dark', 12, 1, 'acme-chat');

        $this->assertStringContainsString('type=flarum-library', $urls[0] ?? '');
        $this->assertStringContainsString('q=dark%20chat', $urls[0] ?? '');
        $this->assertStringContainsString('&tags[]=realtime&tags[]=messages', urldecode($urls[0] ?? ''));
    }

    public function test_an_unknown_category_never_reaches_the_url(): void
    {
        [$p, $urls] = $this->packagist($this->body(3));

        $p->search('', 12, 1, '&evil=1');

        $this->assertStringNotContainsString('evil', $urls[0] ?? '');
        $this->assertStringNotContainsString('tags', $urls[0] ?? '');
    }

    public function test_flarums_list_of_abandoned_extensions_marks_results_packagist_does_not(): void
    {
        $body = json_encode(['results' => [
            ['name' => 'acme/old', 'abandoned' => false],
            ['name' => 'acme/gone'],
            ['name' => 'acme/forked', 'abandoned' => 'acme/fork'],
            ['name' => 'acme/fine'],
        ]]);

        $p = new Packagist(EnglishTranslator::make(), new Cache($this->dir), FakeHttp::client(fn (): string|false => $body), AbandonedList::fromMap([
            'acme/old' => ['replacement' => 'acme/new'],
            'acme/gone' => [],
            'acme/forked' => ['replacement' => 'acme/maintained'],
        ]));

        $this->assertSame(
            ['acme/old' => 'acme/new', 'acme/gone' => true, 'acme/forked' => 'acme/maintained', 'acme/fine' => false],
            array_column($p->search('acme')['results'], 'abandoned', 'name')
        );
    }

    public function test_browsing_leaves_out_abandoned_extensions(): void
    {
        $body = json_encode(['results' => [
            ['name' => 'acme/listed'],
            ['name' => 'acme/listed-without-replacement'],
            ['name' => 'acme/flagged', 'abandoned' => 'acme/fine'],
            ['name' => 'acme/flagged-without-replacement', 'abandoned' => true],
            ['name' => 'acme/fine', 'abandoned' => false],
        ]]);

        $p = new Packagist(EnglishTranslator::make(), new Cache($this->dir), FakeHttp::client(fn (): string|false => $body), AbandonedList::fromMap([
            'acme/listed' => ['replacement' => 'acme/fine'],
            'acme/listed-without-replacement' => [],
        ]));

        $this->assertSame(['acme/fine'], array_column($p->search('')['results'], 'name'));
        $this->assertSame(['acme/fine'], array_column($p->search('', 12, 1, 'theme')['results'], 'name'), 'a category is browsing too');
        $this->assertSame(
            [
                'acme/listed' => 'acme/fine',
                'acme/listed-without-replacement' => true,
                'acme/flagged' => 'acme/fine',
                'acme/flagged-without-replacement' => true,
                'acme/fine' => false,
            ],
            array_column($p->search('acme', 12, 1, 'theme')['results'], 'abandoned', 'name'),
            'a search within a category still finds them'
        );
    }

    public function test_browsing_skips_a_page_with_nothing_but_abandoned_extensions(): void
    {
        [$p, $urls] = $this->pages([2 => ['name' => 'acme/old', 'abandoned' => true], 3 => ['name' => 'acme/fine']]);

        $found = $p->search('', 12, 2, 'language');

        $this->assertSame(['acme/fine'], array_column($found['results'], 'name'));
        $this->assertSame(3, $found['page'], 'the next page asked for has to follow the one shown');
        $this->assertStringContainsString('&tags[]=locale&tags[]=language', urldecode($urls[1] ?? ''));
    }

    public function test_skipping_stops_at_the_last_page(): void
    {
        $old = ['name' => 'acme/old', 'abandoned' => true];
        [$p, $urls] = $this->pages(array_fill(1, 30, $old));

        $found = $p->search('', 12, Packagist::LAST_PAGE - 1);

        $this->assertCount(2, $urls);
        $this->assertSame([], $found['results']);
        $this->assertSame(Packagist::LAST_PAGE, $found['page']);
        $this->assertFalse($found['more'], 'a later page would be clamped back to this one');
    }

    /**
     * @param array<int,array<string,mixed>> $pages the one result on each page, all with a next page
     * @return array{0: Packagist, 1: \ArrayObject<int,string>}
     */
    private function pages(array $pages): array
    {
        $urls = new \ArrayObject();

        $p = new Packagist(EnglishTranslator::make(), new Cache($this->dir), FakeHttp::client(function (string $url) use ($urls, $pages): string|false {
            $urls->append($url);
            preg_match('/&page=(\d+)/', $url, $m);

            return json_encode(['results' => [$pages[(int) $m[1]]], 'next' => 'https://packagist.org/...']);
        }), new AbandonedList());

        return [$p, $urls];
    }

    public function test_an_unreachable_packagist_is_reported_not_silently_empty(): void
    {
        /*
         * "Nothing found" and "could not reach Packagist" look identical on
         * screen and mean opposite things: the first ends a search, the second
         * means try again in a minute.
         */
        $p = new Packagist(EnglishTranslator::make(), new Cache($this->dir), FakeHttp::client(fn (): null => null), new AbandonedList());
        $found = $p->search('');

        $this->assertSame([], $found['results']);
        $this->assertNotNull($found['error']);
        $this->assertFalse($found['more']);
    }
}
