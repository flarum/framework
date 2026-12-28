<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\PostResource;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\Test;

/**
 * An after hook that drops rows leaves a page short of the limit. Without a
 * total, whether another page follows has to come from the searcher's
 * look-ahead, not from the page being full.
 */
class ShortPageWithoutTotalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extend(
            (new Extend\ApiResource(PostResource::class))
                ->endpoint(Endpoint\Index::class, fn (Endpoint\Index $endpoint) => $endpoint
                    ->limit(2)
                    ->after(fn (Context $context, Collection $posts) => $posts->reject(fn (Post $post) => $post->id === 3)->values()))
        );

        $discussions = $posts = [];

        foreach (range(1, 3) as $id) {
            $date = Carbon::parse('2020-01-01')->addDays($id)->toDateTimeString();

            $discussions[] = ['id' => $id, 'title' => "Discussion $id", 'user_id' => 1, 'first_post_id' => $id, 'comment_count' => 1, 'created_at' => $date, 'last_posted_at' => $date];
            $posts[] = ['id' => $id, 'discussion_id' => $id, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => "<t><p>Post $id</p></t>", 'created_at' => $date];
        }

        $this->prepareDatabase([
            Discussion::class => $discussions,
            Post::class => $posts,
        ]);
    }

    #[Test]
    public function the_api_links_to_the_next_page_when_more_posts_follow_a_short_one(): void
    {
        $response = $this->send(
            $this->request('GET', '/api/posts')->withQueryParams([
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
        $response = $this->send($this->request('GET', '/posts'));

        $body = (string) $response->getBody();

        preg_match('/<script id="flarum-json-payload" type="application\/json">(.+?)<\/script>/s', $body, $matches);
        $document = json_decode(html_entity_decode($matches[1]), true)['apiDocument'];

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertLessThan(2, count($document['data']), 'The fixture no longer gives a short page.');
        $this->assertStringContainsString('<link rel="next"', $body);
    }
}
