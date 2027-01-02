<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\content;

use Carbon\Carbon;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A tag's page is the discussion list filtered to one tag, so it has to page
 * the way the discussion list does: the page size is whatever the discussions
 * index endpoint is configured with, not a number of its own.
 */
class TagPageSizeTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Endpoint\Index::class, fn (Endpoint\Index $endpoint) => $endpoint->limit(2))
        );

        $discussions = [];
        $links = [];

        foreach (range(1, 5) as $id) {
            $date = Carbon::parse('2020-01-01')->addDays($id)->toDateTimeString();

            $discussions[] = [
                'id' => $id,
                'title' => "Discussion $id",
                'created_at' => $date,
                'last_posted_at' => $date,
                'user_id' => 1,
                'comment_count' => 1,
                'is_private' => 0,
            ];
            $links[] = ['discussion_id' => $id, 'tag_id' => 1];
        }

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'Plain', 'slug' => 'plain', 'position' => 0],
            ],
            Discussion::class => $discussions,
            'discussion_tag' => $links,
        ]);
    }

    /**
     * @return array{titles: string[], limit: int, offset: int}
     */
    protected function page(int $page): array
    {
        $response = $this->send(
            $this->request('GET', '/t/plain')->withQueryParams($page > 1 ? ['page' => $page] : [])
        );

        $this->assertEquals(200, $response->getStatusCode());

        preg_match('/<script id="flarum-json-payload" type="application\/json">(.+?)<\/script>/s', (string) $response->getBody(), $matches);

        $document = json_decode(html_entity_decode($matches[1]), true)['apiDocument'];

        return [
            'titles' => array_values(array_map(
                fn (array $d) => $d['attributes']['title'],
                array_filter($document['data'] ?? [], fn (array $d): bool => $d['type'] === 'discussions')
            )),
            'limit' => $document['meta']['page']['limit'],
            'offset' => $document['meta']['page']['offset'],
        ];
    }

    #[Test]
    public function the_first_page_uses_the_page_size_of_the_discussions_endpoint()
    {
        $page = $this->page(1);

        $this->assertEquals(2, $page['limit']);
        $this->assertEquals(0, $page['offset']);
        $this->assertEquals(['Discussion 5', 'Discussion 4'], $page['titles']);
    }

    #[Test]
    public function the_discussions_are_not_counted()
    {
        // Nothing on the page shows the total, and counting every discussion in
        // a large tag can cost more than the page itself.
        $db = $this->database();
        $db->enableQueryLog();

        $response = $this->send($this->request('GET', '/t/plain'));

        $queries = array_column($db->getQueryLog(), 'query');
        $db->flushQueryLog();

        $this->assertEquals(200, $response->getStatusCode());

        $discussions = $db->getTablePrefix().'discussions';
        $counts = array_filter(
            $queries,
            fn (string $sql): bool => preg_match("/count\\(\\*\\) as aggregate from $discussions\\b/i", str_replace(['`', '"'], '', $sql)) === 1
        );

        $this->assertSame([], array_values($counts));
    }

    #[Test]
    public function later_pages_continue_from_the_end_of_the_previous_one()
    {
        $second = $this->page(2);
        $third = $this->page(3);

        $this->assertEquals(2, $second['offset']);
        $this->assertEquals(['Discussion 3', 'Discussion 2'], $second['titles']);

        $this->assertEquals(4, $third['offset']);
        $this->assertEquals(['Discussion 1'], $third['titles']);
    }

    /**
     * @return array{title: string, links: array<string, string>} The links are keyed by their `rel`.
     */
    protected function head(string $path, int $page = 1): array
    {
        $response = $this->send(
            $this->request('GET', $path)->withQueryParams($page > 1 ? ['page' => $page] : [])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $body = (string) $response->getBody();

        preg_match('/<title>(.*?)<\/title>/s', $body, $title);
        preg_match_all('/<link rel="(canonical|prev|next)" href="([^"]*)">/', $body, $links);

        return [
            'title' => $title[1],
            'links' => array_combine($links[1], $links[2]),
        ];
    }

    #[Test]
    public function later_pages_carry_their_page_number_and_pagination_links()
    {
        $head = $this->head('/t/plain', 2);

        $this->assertStringContainsString('Plain: Page 2', $head['title']);
        $this->assertEquals([
            'prev' => 'http://localhost/t/plain',
            'next' => 'http://localhost/t/plain?page=3',
            'canonical' => 'http://localhost/t/plain?page=2',
        ], $head['links']);
    }

    #[Test]
    public function the_first_page_links_to_the_next_one_without_a_page_parameter_of_its_own()
    {
        $head = $this->head('/t/plain');

        $this->assertStringNotContainsString('Page', $head['title']);
        $this->assertEquals([
            'next' => 'http://localhost/t/plain?page=2',
            'canonical' => 'http://localhost/t/plain',
        ], $head['links']);
    }

    #[Test]
    public function the_last_page_has_no_next_link()
    {
        $this->assertEquals([
            'prev' => 'http://localhost/t/plain?page=2',
            'canonical' => 'http://localhost/t/plain?page=3',
        ], $this->head('/t/plain', 3)['links']);
    }

    #[Test]
    public function the_canonical_is_the_tags_own_url_whichever_one_was_requested()
    {
        $this->setting('slug_driver_'.Tag::class, 'id_with_slug');

        $this->assertEquals([
            'prev' => 'http://localhost/t/1-plain',
            'next' => 'http://localhost/t/1-plain?page=3',
            'canonical' => 'http://localhost/t/1-plain?page=2',
        ], $this->head('/t/1-an-old-slug', 2)['links']);
    }

    #[Test]
    public function a_slug_outside_ascii_keeps_its_page_parameter()
    {
        $this->app();
        Tag::query()->whereKey(1)->update(['slug' => '标签']);

        $url = 'http://localhost/t/'.rawurlencode('标签');

        $this->assertEquals([
            'prev' => $url,
            'next' => "$url?page=3",
            'canonical' => "$url?page=2",
        ], $this->head('/t/'.rawurlencode('标签'), 2)['links']);
    }

    /**
     * @return string[] The previous and next links in the content shown without JavaScript.
     */
    protected function contentPaginationLinks(string $path, int $page): array
    {
        $response = $this->send(
            $this->request('GET', $path)->withQueryParams(['page' => $page])
        );

        $this->assertEquals(200, $response->getStatusCode());

        preg_match_all('/<a href="([^"]*\?page=\d+)">/', (string) $response->getBody(), $links);

        return array_map(html_entity_decode(...), $links[1]);
    }

    #[Test]
    #[DataProvider('slugs')]
    public function the_pagination_links_in_the_content_lead_to_the_tags_own_pages(?string $driver, string $slug, string $expected)
    {
        if ($driver) {
            $this->setting('slug_driver_'.Tag::class, $driver);
        }

        $this->app();
        Tag::query()->whereKey(1)->update(['slug' => $slug]);

        $links = $this->contentPaginationLinks("/t/$expected", 2);

        $this->assertEquals([
            "http://localhost/t/$expected?page=1",
            "http://localhost/t/$expected?page=3",
        ], $links);

        foreach ($links as $link) {
            parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

            $response = $this->send(
                $this->request('GET', (string) parse_url($link, PHP_URL_PATH))->withQueryParams($query)
            );

            $this->assertEquals(200, $response->getStatusCode(), $link);
        }
    }

    public static function slugs(): array
    {
        return [
            'default driver' => [null, 'plain', 'plain'],
            'id_with_slug driver' => ['id_with_slug', 'plain', '1-plain'],
            'URL syntax in the slug' => [null, 'c#?%', 'c%23%3F%25'],
            'non-ASCII slug' => [null, '标签', '%E6%A0%87%E7%AD%BE'],
        ];
    }

    #[Test]
    public function a_page_past_the_last_one_is_not_found()
    {
        $response = $this->send(
            $this->request('GET', '/t/plain')->withQueryParams(['page' => 4])
        );

        $this->assertEquals(404, $response->getStatusCode());
    }

    #[Test]
    #[DataProvider('rejectedQueries')]
    public function a_query_the_api_rejects_answers_with_the_status_of_its_error(array $query, int $status)
    {
        $response = $this->send(
            $this->request('GET', '/t/plain')->withQueryParams($query)
        );

        $this->assertEquals($status, $response->getStatusCode());
    }

    public static function rejectedQueries(): array
    {
        return [
            'search term that is not a string' => [['q' => ['x']], 400],
            'the same on a later page' => [['q' => ['x'], 'page' => 2], 400],
            'invalid filter value' => [['filter' => ['created' => ['x']]], 422],
            'page number out of range' => [['page' => '99999999999999999999'], 400],
        ];
    }
}
