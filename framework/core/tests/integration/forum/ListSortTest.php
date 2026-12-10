<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ListSortTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'Older', 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1, 'created_at' => '2020-01-01 00:00:00', 'last_posted_at' => '2020-01-01 00:00:00'],
                ['id' => 2, 'title' => 'Newer', 'user_id' => 1, 'first_post_id' => 2, 'comment_count' => 1, 'created_at' => '2021-01-01 00:00:00', 'last_posted_at' => '2021-01-01 00:00:00'],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Older</p></t>', 'created_at' => '2020-01-01 00:00:00'],
                ['id' => 2, 'discussion_id' => 2, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Newer</p></t>', 'created_at' => '2021-01-01 00:00:00'],
            ],
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function preloaded(string $path, array $query): array
    {
        $response = $this->send(
            $this->request('GET', $path)->withQueryParams($query)
        );

        $this->assertEquals(200, $response->getStatusCode());

        preg_match('/<script id="flarum-json-payload" type="application\/json">(.+?)<\/script>/s', (string) $response->getBody(), $matches);

        $payload = json_decode(html_entity_decode($matches[1]), true);

        return $payload['apiDocument']['data'];
    }

    #[Test]
    public function a_sort_given_as_an_array_lists_discussions_in_the_default_order()
    {
        $discussions = $this->preloaded('/all', ['sort' => ['oldest']]);

        $this->assertEquals(['2', '1'], array_column($discussions, 'id'));
    }

    #[Test]
    public function a_sort_given_as_an_array_lists_posts_in_the_default_order()
    {
        $posts = $this->preloaded('/posts', ['sort' => ['oldest']]);

        $this->assertEquals(['2', '1'], array_column($posts, 'id'));
    }

    #[Test]
    public function a_filter_given_as_a_string_is_ignored_by_the_discussion_list()
    {
        $discussions = $this->preloaded('/all', ['filter' => 'x']);

        $this->assertEquals(['2', '1'], array_column($discussions, 'id'));
    }

    #[Test]
    public function a_filter_given_as_a_string_is_ignored_by_the_post_list()
    {
        $posts = $this->preloaded('/posts', ['filter' => 'x']);

        $this->assertEquals(['2', '1'], array_column($posts, 'id'));
    }

    #[Test]
    public function a_filter_given_as_a_list_is_ignored_by_the_discussion_list()
    {
        $discussions = $this->preloaded('/all', ['filter' => ['x']]);

        $this->assertEquals(['2', '1'], array_column($discussions, 'id'));
    }

    #[Test]
    public function a_filter_given_as_a_string_is_ignored_by_a_discussion_search()
    {
        $this->assertEquals([], $this->preloaded('/all', ['filter' => 'x', 'q' => 'nothingmatchesthis']));
    }

    #[Test]
    public function a_filter_given_as_a_string_is_ignored_by_a_post_search()
    {
        $this->assertEquals([], $this->preloaded('/posts', ['filter' => 'x', 'q' => 'nothingmatchesthis']));
    }
}
