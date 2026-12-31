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
use Flarum\ExtensionManager\Discover\Catalogue;
use Flarum\ExtensionManager\Discover\FlarumOrg;
use Flarum\ExtensionManager\Discover\Packagist;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class FlarumOrgTest extends TestCase
{
    private string $dir;

    /** @var list<RequestInterface> */
    private array $sent = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mw-flarum-org-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    /**
     * Packagist always has `acme/from-packagist`, with a next page.
     *
     * @param Response|null $answer flarum.org's, null when it can't be reached
     * @param array<string,array{q?:string,tags?:list<string>,type?:string}> $categories
     */
    private function catalogue(?Response $answer, array $categories = Packagist::CATEGORIES, ?AbandonedList $abandoned = null): Catalogue
    {
        $http = new Client(['handler' => function (RequestInterface $request) use ($answer): PromiseInterface {
            $this->sent[] = $request;

            return match (true) {
                $request->getUri()->getHost() === 'packagist.org' => Create::promiseFor(new Response(200, [], (string) json_encode([
                    'results' => [['name' => 'acme/from-packagist']], 'next' => 'https://packagist.org/...',
                ]))),
                $answer === null => Create::rejectionFor(new ConnectException('down', $request)),
                default => Create::promiseFor($answer),
            };
        }]);

        return new Catalogue(
            EnglishTranslator::make(),
            new Cache($this->dir.'/packagist'),
            $http,
            $abandoned ?? new AbandonedList(),
            new FlarumOrg(new Cache($this->dir.'/flarum-org', 300), $http, 2),
            $categories,
        );
    }

    /** @param array<string,mixed> ...$rows */
    private function answer(array ...$rows): Response
    {
        return new Response(200, [], (string) json_encode(['data' => $rows, 'meta' => ['page' => 1, 'per_page' => 12, 'total' => 40, 'has_more' => true]]));
    }

    /** @return list<string> */
    private function hosts(): array
    {
        return array_map(fn (RequestInterface $r): string => $r->getUri()->getHost(), $this->sent);
    }

    /** @param array<string,mixed> $row */
    private function first(array $row): mixed
    {
        return $this->catalogue($this->answer($row + ['package' => 'acme/foo']))->searchFrom('', 'foo')['results'][0];
    }

    public function test_it_gives_what_the_card_shows(): void
    {
        $found = $this->catalogue($this->answer([
            'package' => 'fof/upload', 'name' => 'FoF Upload', 'description' => 'Uploads.', 'url' => 'https://flarum.org/extensions/fof/upload',
            'downloads' => 261061, 'released_at' => '2026-12-21T07:33:32Z', 'abandoned' => false, 'replacement_package' => null,
            'author' => ['name' => 'Friends of Flarum', 'url' => 'https://flarum.org/extensions/fof', 'verified' => true], 'support_url' => 'https://discuss.flarum.org/d/4154',
            'icon' => ['type' => 'font-awesome', 'class' => 'fas fa-file-arrow-up', 'color' => '#ffffff', 'background_color' => '#e74c3c'],
        ]))->searchFrom('', 'upload');

        $this->assertSame([
            'results' => [[
                'name' => 'fof/upload', 'title' => 'FoF Upload', 'description' => 'Uploads.', 'downloads' => 261061, 'abandoned' => false,
                'url' => 'https://flarum.org/extensions/fof/upload', 'supportUrl' => 'https://discuss.flarum.org/d/4154',
                'releasedAt' => '2026-12-21T07:33:32Z', 'author' => ['name' => 'Friends of Flarum', 'url' => 'https://flarum.org/extensions/fof', 'verified' => true],
                'icon' => ['name' => 'fas fa-file-arrow-up', 'image' => null, 'color' => '#ffffff', 'backgroundColor' => '#e74c3c'],
            ]],
            'total' => 40, 'error' => null, 'more' => true, 'page' => 1, 'source' => 'flarum.org',
        ], $found);
    }

    public function test_every_forum_asks_for_the_same_address_and_says_nothing_about_itself(): void
    {
        $catalogue = $this->catalogue($this->answer(['package' => 'acme/foo']));

        $catalogue->searchFrom('flarum.org', '  Dark   MODE ', 12, 2, 'theme');
        $catalogue->searchFrom('', '');

        $this->assertSame('https://flarum.org/api/public/v1/extensions?category=theme&flarum=2&page=2&q=dark%20mode', (string) $this->sent[0]->getUri());
        $this->assertSame('https://flarum.org/api/public/v1/extensions?flarum=2', (string) $this->sent[1]->getUri());
        $this->assertSame(['User-Agent', 'Host', 'Accept'], array_values(array_intersect(['User-Agent', 'Host', 'Accept'], array_keys($this->sent[0]->getHeaders()))));
        $this->assertCount(3, $this->sent[0]->getHeaders());
        $this->assertSame(Packagist::USER_AGENT, $this->sent[0]->getHeaderLine('User-Agent'));
    }

    public static function unusable(): iterable
    {
        yield 'no connection' => [null];
        yield 'not deployed' => [new Response(404, [], '{"message":"The route could not be found."}')];
        yield 'rate limited' => [new Response(429, [], '{}')];
        yield 'a challenge page' => [new Response(200, [], '<!DOCTYPE html><title>Just a moment...</title>')];
        yield 'an error with a body that would do' => [new Response(503, [], '{"data":[{"package":"acme/foo"}],"meta":{}}')];
        yield 'a redirect' => [new Response(302, ['Location' => 'https://example.com/'])];
        yield 'another shape' => [new Response(200, [], '{"data":"no","meta":{}}')];
        yield 'nothing readable' => [new Response(200, [], '{"data":[1,null,{"package":"../x"}],"meta":{"has_more":true}}')];
        yield 'nothing found' => [new Response(200, [], '{"data":[],"meta":{"total":0,"has_more":false}}')];
    }

    #[DataProvider('unusable')]
    public function test_packagist_answers_when_flarum_org_does_not(?Response $answer): void
    {
        $found = $this->catalogue($answer)->searchFrom('', 'foo');

        $this->assertSame(['acme/from-packagist'], array_column($found['results'], 'name'));
        $this->assertNull($found['error']);
        $this->assertSame('packagist', $found['source']);
    }

    public function test_a_failure_is_remembered_but_a_refused_search_is_not(): void
    {
        $down = $this->catalogue(null);
        $down->searchFrom('', 'foo');
        $down->searchFrom('', 'bar');
        $this->assertSame(['flarum.org', 'packagist.org', 'packagist.org'], $this->hosts());

        exec('rm -rf '.escapeshellarg($this->dir));
        $this->sent = [];

        $refused = $this->catalogue(new Response(422, [], '{}'));
        $refused->searchFrom('', 'foo');
        $refused->searchFrom('', 'bar');
        $this->assertSame(['flarum.org', 'packagist.org', 'flarum.org', 'packagist.org'], $this->hosts());
    }

    public function test_browsing_is_kept_and_searches_are_not(): void
    {
        $catalogue = $this->catalogue($this->answer(['package' => 'acme/foo']));

        $this->assertSame($catalogue->searchFrom('', ''), $catalogue->searchFrom('', ''));
        $this->assertCount(1, $this->sent);

        $catalogue->searchFrom('', 'foo');
        $catalogue->searchFrom('', 'foo');
        $this->assertCount(3, $this->sent);
    }

    public function test_later_pages_come_from_where_the_first_did(): void
    {
        $catalogue = $this->catalogue($this->answer(['package' => 'acme/foo']));

        $this->assertSame('packagist', $catalogue->searchFrom('packagist', 'foo', 12, 2)['source']);
        $this->assertSame(['packagist.org'], $this->hosts());

        $down = $this->catalogue(null)->searchFrom('flarum.org', 'foo', 12, 2);

        $this->assertSame([], $down['results']);
        $this->assertNotNull($down['error']);
        $this->assertTrue($down['more'], 'so it can be asked for again');
        $this->assertSame(['packagist.org', 'flarum.org'], $this->hosts());
    }

    public function test_a_caller_that_does_not_name_a_source_pages_through_packagist(): void
    {
        $catalogue = $this->catalogue($this->answer(['package' => 'acme/foo']));

        $catalogue->search('foo');
        $catalogue->search('foo', 12, 2);
        $catalogue->searchFrom('', 'foo', 12, 2);

        $this->assertSame(['packagist.org', 'packagist.org', 'packagist.org'], $this->hosts());
    }

    public function test_a_full_name_flarum_org_does_not_have_yet_is_looked_up_on_packagist(): void
    {
        $catalogue = $this->catalogue($this->answer(['package' => 'acme/foo-bar']));

        $this->assertSame('packagist', $catalogue->searchFrom('', 'Acme/New')['source']);
        $this->assertSame('packagist', $catalogue->searchFrom('', 'me/foo')['source'], "another vendor's name that contains it");
        $this->assertSame('flarum.org', $catalogue->searchFrom('', 'acme/foo-bar')['source']);
        $this->assertSame('flarum.org', $catalogue->searchFrom('', 'acme/fo')['source'], 'a name still being typed');
        $this->assertSame('flarum.org', $catalogue->searchFrom('', 'acme')['source']);
    }

    public function test_browsing_only_abandoned_extensions_falls_back_too(): void
    {
        $catalogue = $this->catalogue($this->answer(['package' => 'acme/old']), abandoned: AbandonedList::fromMap(['acme/old' => []]));

        $this->assertSame('packagist', $catalogue->searchFrom('', '')['source']);
    }

    public function test_the_end_of_the_results_is_not_a_failure(): void
    {
        $found = $this->catalogue(new Response(200, [], '{"data":[],"meta":{"total":12,"has_more":false}}'))->searchFrom('flarum.org', 'foo', 12, 2);

        $this->assertNull($found['error']);
        $this->assertFalse($found['more']);
        $this->assertSame('flarum.org', $found['source']);
    }

    public function test_packagist_keeps_the_categories_flarum_org_does_not_have(): void
    {
        $catalogue = $this->catalogue($this->answer(['package' => 'acme/foo']), ['theme' => ['q' => 'skin'], 'acme-chat' => ['q' => 'chat']] + Packagist::CATEGORIES);

        foreach (['library', 'acme-chat', 'theme'] as $category) {
            $this->assertSame('packagist', $catalogue->searchFrom('', '', 12, 1, $category)['source'], $category);
        }

        $all = $this->catalogue($this->answer(['package' => 'acme/foo']), ['' => ['q' => 'chat']] + Packagist::CATEGORIES);
        $this->assertSame('packagist', $all->searchFrom('', '')['source']);

        $this->assertSame('flarum.org', $catalogue->searchFrom('', '', 12, 1, 'widget')['source']);
    }

    public function test_packagist_skips_to_its_own_next_page(): void
    {
        $list = AbandonedList::fromMap(['acme/from-packagist' => []]);
        $this->catalogue(null, abandoned: $list)->searchFrom('', '');

        $this->assertSame(['flarum.org'], array_values(array_diff($this->hosts(), ['packagist.org'])));
        $this->assertCount(1 + Packagist::LAST_PAGE, $this->sent);
    }

    public function test_flarums_list_of_abandoned_extensions_counts_here_too(): void
    {
        $answer = fn (): Response => $this->answer(
            ['package' => 'acme/old', 'abandoned' => false],
            ['package' => 'acme/gone', 'abandoned' => true, 'replacement_package' => 'acme/new'],
            ['package' => 'acme/ended', 'abandoned' => true, 'replacement_package' => null],
            ['package' => 'acme/fine', 'abandoned' => false],
        );
        $list = AbandonedList::fromMap(['acme/old' => ['replacement' => 'acme/new']]);

        $this->assertSame(
            ['acme/old' => 'acme/new', 'acme/gone' => 'acme/new', 'acme/ended' => true, 'acme/fine' => false],
            array_column($this->catalogue($answer(), abandoned: $list)->searchFrom('', 'acme')['results'], 'abandoned', 'name')
        );
        $this->assertSame(['acme/fine'], array_column($this->catalogue($answer(), abandoned: $list)->searchFrom('', '')['results'], 'name'));
    }

    public function test_an_image_icon(): void
    {
        $url = 'https://flarum.org/storage/extension-icons/0d7f.svg?v=0123456789abcdef';

        $this->assertSame(
            ['name' => null, 'image' => $url, 'color' => null, 'backgroundColor' => '#000000'],
            $this->first(['icon' => ['type' => 'image', 'url' => $url, 'background_color' => '#000000']])['icon']
        );
    }

    public function test_the_icon_classes_it_takes(): void
    {
        foreach (['fa-solid fa-file-arrow-up', 'fa-brands fa-github', 'far fa-star', 'fa-brands fa-github fa-flip-vertical fa-rotate-90'] as $class) {
            $this->assertSame($class, $this->first(['icon' => ['class' => $class]])['icon']['name']);
        }

        foreach (['fa-solid', 'fa-solid fa-tag fa-stack-2x', 'fa-solid fa-tag fa-spin', 'Modal fas fa-tag', "fas fa-tag\nfoo"] as $class) {
            $this->assertNull($this->first(['icon' => ['class' => $class]])['icon'], $class);
        }
    }

    public function test_only_a_plain_true_marks_an_author_as_trusted(): void
    {
        $this->assertTrue($this->first(['author' => ['name' => 'A', 'verified' => true]])['author']['verified']);

        foreach ([[], ['verified' => false], ['verified' => null], ['verified' => 1], ['verified' => 'true']] as $not) {
            $this->assertFalse($this->first(['author' => ['name' => 'A'] + $not])['author']['verified']);
        }
    }

    public function test_addresses_colours_and_classes_of_another_shape_are_dropped(): void
    {
        foreach (['javascript:alert(1)', 'http://flarum.org/x.png', 'https://flarum.org.evil.test/x.png', 'https://flarum.org@evil.test/x.png', '//flarum.org/x', ['x'], 5] as $bad) {
            $row = $this->first(['url' => $bad, 'support_url' => $bad, 'author' => ['name' => 'A', 'url' => $bad], 'icon' => ['type' => 'image', 'url' => $bad]]);

            $this->assertNull($row['url']);
            $this->assertNull($row['supportUrl']);
            $this->assertSame(['name' => 'A', 'url' => null, 'verified' => false], $row['author']);
            $this->assertNull($row['icon']);
        }

        $icon = $this->first(['icon' => ['class' => 'fas fa-tag', 'color' => 'red;position:fixed', 'background_color' => 'url(https://evil.test)']])['icon'];
        $this->assertNull($icon['color']);
        $this->assertNull($icon['backgroundColor']);
    }

    public function test_missing_and_mistyped_details_leave_a_usable_result(): void
    {
        $this->assertSame([
            'name' => 'acme/foo', 'title' => null, 'description' => '', 'downloads' => 0, 'abandoned' => false, 'url' => null,
            'supportUrl' => null, 'releasedAt' => null, 'author' => null, 'icon' => null,
        ], $this->first(['name' => ['x'], 'description' => null, 'downloads' => 'many', 'released_at' => 'soon-ish', 'author' => 'A', 'icon' => 'fa-x', 'replacement_package' => 5]));
    }
}
