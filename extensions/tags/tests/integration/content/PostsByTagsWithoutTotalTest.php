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
use Flarum\Api\Resource\PostResource;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * Filtering posts by several tags joins a row per matching tag, so a page of
 * rows can hold fewer distinct posts than the page size. Without a total,
 * whether another page follows has to come from the searcher's look-ahead,
 * not from the page being full.
 */
class PostsByTagsWithoutTotalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $this->extend(
            (new Extend\ApiResource(PostResource::class))
                ->endpoint(Endpoint\Index::class, fn (Endpoint\Index $endpoint) => $endpoint->limit(2))
        );

        $discussions = $posts = $links = [];

        foreach (range(1, 3) as $id) {
            $date = Carbon::parse('2020-01-01')->addDays($id)->toDateTimeString();

            $discussions[] = ['id' => $id, 'title' => "Discussion $id", 'user_id' => 1, 'first_post_id' => $id, 'comment_count' => 1, 'created_at' => $date, 'last_posted_at' => $date];
            $posts[] = ['id' => $id, 'discussion_id' => $id, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => "<t><p>Post $id</p></t>", 'created_at' => $date];
            $links[] = ['discussion_id' => $id, 'tag_id' => 1];
            $links[] = ['discussion_id' => $id, 'tag_id' => 2];
        }

        $this->prepareDatabase([
            Tag::class => [
                ['id' => 1, 'name' => 'One', 'slug' => 'one', 'position' => 0],
                ['id' => 2, 'name' => 'Two', 'slug' => 'two', 'position' => 1],
            ],
            Discussion::class => $discussions,
            Post::class => $posts,
            'discussion_tag' => $links,
        ]);
    }

    #[Test]
    public function the_api_links_to_the_next_page_when_more_posts_follow_a_short_one(): void
    {
        $response = $this->send(
            $this->request('GET', '/api/posts')->withQueryParams([
                'filter' => ['tag' => '1,2'],
                'sort' => '-createdAt',
                'page' => ['total' => '0'],
            ])
        );

        $document = json_decode((string) $response->getBody(), true);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertLessThan(2, count($document['data']), 'The fixture no longer gives a short page.');
        $this->assertArrayHasKey('next', $document['links'] ?? []);
    }

    #[Test]
    public function the_posts_page_links_to_the_next_page_when_more_posts_follow_a_short_one(): void
    {
        $response = $this->send(
            $this->request('GET', '/posts')->withQueryParams(['filter' => ['tag' => '1,2']])
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringContainsString('<link rel="next"', (string) $response->getBody());
    }
}
