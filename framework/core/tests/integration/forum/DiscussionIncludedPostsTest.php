<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\forum;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\PostResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Post\Post;
use Flarum\Testing\integration\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class DiscussionIncludedPostsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'Forty-one comments', 'user_id' => 1, 'first_post_id' => 1, 'last_post_id' => 41, 'comment_count' => 41, 'last_post_number' => 41],
            ],
            Post::class => array_map(
                fn (int $number): array => ['id' => $number, 'discussion_id' => 1, 'number' => $number, 'user_id' => 1, 'type' => 'comment', 'content' => "<t><p>Post $number</p></t>"],
                range(1, 41)
            ),
        ]);
    }

    private function highlightPosts(int ...$ids): void
    {
        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->fields(fn (): array => [
                    Schema\Relationship\ToMany::make('highlightedPosts')
                        ->type('posts')
                        ->includable()
                        ->get(fn (Discussion $discussion) => $discussion->posts()->findMany($ids)->all()),
                ])
                ->endpoint(Endpoint\Show::class, fn (Endpoint\Show $endpoint) => $endpoint->addDefaultInclude(['highlightedPosts', 'highlightedPosts.fans'])),
            (new Extend\ApiResource(PostResource::class))
                ->fields(fn (): array => [
                    Schema\Str::make('listed')
                        ->get(fn (Post $post, Context $context): string => $context->listing(PostResource::class) ? 'yes' : 'no'),
                    Schema\Relationship\ToMany::make('fans')
                        ->type('users')
                        ->includable()
                        ->meta([Schema\Integer::make('count')->get(fn (): int => 1)])
                        ->get(fn (Post $post): array => [$post->user]),
                ])
        );
    }

    private function html(?int $page = null): string
    {
        $response = $this->send($this->request('GET', '/d/1')->withQueryParams($page ? ['page' => $page] : []));

        $this->assertEquals(200, $response->getStatusCode());

        return (string) $response->getBody();
    }

    private function apiDocument(string $html): array
    {
        preg_match('/<script id="flarum-json-payload" type="application\/json">(.*?)<\/script>/s', $html, $matches);

        return json_decode($matches[1], true)['apiDocument'];
    }

    /**
     * @return array[]
     */
    private function posts(array $apiDocument): array
    {
        return array_values(array_filter($apiDocument['included'], fn (array $resource): bool => $resource['type'] === 'posts'));
    }

    /**
     * @return int[]
     */
    private function postIds(array $apiDocument): array
    {
        $ids = array_map('intval', array_column($this->posts($apiDocument), 'id'));

        sort($ids);

        return $ids;
    }

    public static function pages(): array
    {
        return [
            'first page' => [1, range(1, 20), [...range(1, 20), 30, 41]],
            'middle page' => [2, range(21, 40), [1, 5, ...range(21, 41)]],
            'last page' => [3, [41], [1, 5, 30, 41]],
        ];
    }

    #[Test]
    #[DataProvider('pages')]
    public function posts_the_discussion_includes_are_preloaded_whichever_page_is_shown(int $page, array $listed, array $preloaded)
    {
        $this->highlightPosts(5, 30);

        $html = $this->html($page);
        $apiDocument = $this->apiDocument($html);

        $this->assertSame($preloaded, $this->postIds($apiDocument));
        $this->assertSame(array_map('strval', $listed), $apiDocument['meta']['pagePostIds'] ?? null);

        preg_match_all('/<p>Post (\d+)<\/p>/', $html, $matches);

        $this->assertSame($listed, array_map('intval', $matches[1]), 'Only the page is in the no-JS content');
    }

    #[Test]
    public function a_post_both_listed_and_included_is_the_listed_one_with_what_the_discussion_included_of_it()
    {
        $this->highlightPosts(5, 30);

        $posts = array_column($this->posts($this->apiDocument($this->html())), null, 'id');

        $this->assertSame('yes', $posts[5]['attributes']['listed']);
        $this->assertSame([['type' => 'users', 'id' => '1']], $posts[5]['relationships']['fans']['data'] ?? null);

        $this->assertSame('no', $posts[30]['attributes']['listed']);
    }
}
