<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\api\posts;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Tags\Testing\RetrievesRepresentativeTags;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class TagFilterTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use RetrievesRepresentativeTags;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $discussions = [];
        $posts = [];
        $discussionTags = [];

        $tagsByDiscussion = [1 => [1, 2], 2 => [1, 2], 3 => [1, 2], 4 => [2], 5 => [], 6 => [9]];

        foreach ($tagsByDiscussion as $id => $tagIds) {
            $createdAt = Carbon::parse('2025-01-01 00:00:00')->addMinutes($id);

            $discussions[] = ['id' => $id, 'title' => "Discussion $id", 'user_id' => 1, 'created_at' => $createdAt, 'first_post_id' => $id, 'comment_count' => 1];
            $posts[] = ['id' => $id, 'discussion_id' => $id, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Post</p></t>', 'number' => 1, 'created_at' => $createdAt];

            foreach ($tagIds as $tagId) {
                $discussionTags[] = ['discussion_id' => $id, 'tag_id' => $tagId];
            }
        }

        $discussions[0]['comment_count'] = 2;
        $posts[] = ['id' => 7, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Reply</p></t>', 'number' => 2, 'created_at' => Carbon::parse('2025-01-02 00:00:00')];

        $this->prepareDatabase([
            Tag::class => $this->tags(),
            Discussion::class => $discussions,
            Post::class => $posts,
            'discussion_tag' => $discussionTags,
        ]);
    }

    #[Test]
    public function several_tags_fill_each_page_with_distinct_posts_and_count_posts_once()
    {
        $first = $this->list(['tag' => '1,2'], ['limit' => 2]);
        $second = $this->list(['tag' => '1,2'], ['limit' => 2, 'offset' => 2]);
        $third = $this->list(['tag' => '1,2'], ['limit' => 2, 'offset' => 4]);

        $this->assertEquals([1, 2], $first['ids']);
        $this->assertEquals([3, 4], $second['ids']);
        $this->assertEquals([7], $third['ids']);
        $this->assertEquals(5, $first['body']['meta']['page']['total'] ?? null);
    }

    #[Test]
    #[DataProvider('filters')]
    public function filters_by_the_tags_of_the_posts_discussion(array $filter, array $expected)
    {
        $this->assertEquals($expected, $this->list($filter)['ids']);
    }

    public static function filters(): array
    {
        return [
            'one tag' => [['tag' => '1'], [1, 2, 3, 7]],
            'several tags' => [['tag' => '1,2'], [1, 2, 3, 4, 7]],
            'not one tag' => [['-tag' => '1'], [4, 5, 6]],
            'not several tags' => [['-tag' => '1,2'], [5, 6]],
        ];
    }

    protected function list(array $filter, array $page = []): array
    {
        $response = $this->send(
            $this->request('GET', '/api/posts', ['authenticatedAs' => 1])
                ->withQueryParams(array_filter(['filter' => $filter, 'page' => $page, 'sort' => 'createdAt']))
        );

        $raw = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode(), $raw);

        $body = json_decode($raw, true);

        return ['body' => $body, 'ids' => array_map(fn (array $post): int => (int) $post['id'], $body['data'])];
    }
}
