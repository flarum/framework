<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Carbon\Carbon;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\PostResource;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * The server-rendered lists show no total, and counting every discussion or
 * post a visitor can see can cost more than the page itself, so they ask the
 * API for none. Their pagination links come from the page being followed by
 * another, which the searcher knows without counting.
 */
class ListWithoutTotalTest extends TestCase
{
    private const int PAGE_SIZE = 2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Endpoint\Index::class, fn (Endpoint\Index $endpoint) => $endpoint->limit(self::PAGE_SIZE)),
            (new Extend\ApiResource(PostResource::class))
                ->endpoint(Endpoint\Index::class, fn (Endpoint\Index $endpoint) => $endpoint->limit(self::PAGE_SIZE)),
        );

        $discussions = [];
        $posts = [];

        // Exactly two full pages, so the last one is full and only the
        // searcher can tell that nothing follows it.
        foreach (range(1, 2 * self::PAGE_SIZE) as $id) {
            $date = Carbon::parse('2020-01-01')->addDays($id)->toDateTimeString();

            $discussions[] = ['id' => $id, 'title' => "Discussion $id", 'user_id' => 1, 'first_post_id' => $id, 'comment_count' => 1, 'created_at' => $date, 'last_posted_at' => $date];
            $posts[] = ['id' => $id, 'discussion_id' => $id, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => "<t><p>Post $id</p></t>", 'created_at' => $date];
        }

        $this->prepareDatabase([
            Discussion::class => $discussions,
            Post::class => $posts,
        ]);

        // Selects the LIKE search: MySQL's fulltext index only sees committed rows, not this test's transaction.
        $this->setting('search_cjk_mode', '1');
    }

    public static function lists(): array
    {
        return [
            'discussion list' => ['/all', 'discussions'],
            'discussion search' => ['/all', 'discussions', ['q' => 'Discussion']],
            'post list' => ['/posts', 'posts'],
        ];
    }

    #[Test]
    #[DataProvider('lists')]
    public function the_list_is_not_counted(string $path, string $table, array $query = []): void
    {
        [$document, $counts] = $this->visit($path, $query, $table);

        $this->assertSame([], $counts, 'The list was counted although nothing shows the total.');
        $this->assertArrayNotHasKey('total', $document['meta']['page'] ?? []);
        $this->assertCount(self::PAGE_SIZE, $document['data']);
    }

    #[Test]
    #[DataProvider('lists')]
    public function a_full_page_with_more_after_it_links_to_the_next_one(string $path, string $table, array $query = []): void
    {
        [$document] = $this->visit($path, $query, $table);

        $this->assertArrayHasKey('next', $document['links'] ?? []);
        $this->assertArrayHasKey('next', $this->headLinks($path, $query));
    }

    #[Test]
    #[DataProvider('lists')]
    public function a_last_page_that_happens_to_be_full_links_to_no_next_one(string $path, string $table, array $query = []): void
    {
        [$document] = $this->visit($path, ['page' => 2] + $query, $table);

        $this->assertCount(self::PAGE_SIZE, $document['data']);
        $this->assertArrayNotHasKey('next', $document['links'] ?? []);
        $this->assertArrayNotHasKey('next', $this->headLinks($path, ['page' => 2] + $query));
    }

    #[Test]
    public function the_api_still_counts_when_asked_without_the_opt_out(): void
    {
        // Proves the count query is recognised, so the tests above can't pass
        // only because the pattern never matches.
        $db = $this->database();
        $db->enableQueryLog();

        $response = $this->send($this->request('GET', '/api/discussions'));

        $counts = $this->counts(array_column($db->getQueryLog(), 'query'), 'discussions');
        $db->flushQueryLog();

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertCount(1, $counts);
        $this->assertSame(2 * self::PAGE_SIZE, json_decode((string) $response->getBody(), true)['meta']['page']['total'] ?? null);
    }

    /**
     * @return array{0: array, 1: string[]} the preloaded API document, and the count queries run against the table
     */
    protected function visit(string $path, array $query, string $table): array
    {
        $db = $this->database();
        $db->enableQueryLog();

        $response = $this->send($this->request('GET', $path)->withQueryParams($query));

        $queries = array_column($db->getQueryLog(), 'query');
        $db->flushQueryLog();

        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode());

        preg_match('/<script id="flarum-json-payload" type="application\/json">(.+?)<\/script>/s', $body, $matches);

        return [json_decode(html_entity_decode($matches[1]), true)['apiDocument'], $this->counts($queries, $table)];
    }

    /**
     * @return string[]
     */
    protected function counts(array $queries, string $table): array
    {
        // Identifier quoting differs between drivers, and the table name
        // carries the connection's prefix.
        $table = $this->database()->getTablePrefix().$table;

        return array_values(array_filter(
            $queries,
            fn (string $sql): bool => preg_match("/count\(\*\) as aggregate from \(?\s*(select .*? from )?$table\b/i", str_replace(['`', '"'], '', $sql)) === 1
        ));
    }

    /**
     * @return array<string, string> the head's pagination links, keyed by their `rel`
     */
    protected function headLinks(string $path, array $query): array
    {
        $response = $this->send($this->request('GET', $path)->withQueryParams($query));

        preg_match_all('/<link rel="(canonical|prev|next)" href="([^"]*)">/', (string) $response->getBody(), $matches);

        return array_combine($matches[1], array_map(html_entity_decode(...), $matches[2]));
    }
}
