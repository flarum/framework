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
use Flarum\Post\PostRepository;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class PageRangeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'Twenty comments', 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 20, 'last_post_number' => 20],
                ['id' => 2, 'title' => 'Another', 'user_id' => 1, 'first_post_id' => 1001, 'comment_count' => 1, 'last_post_number' => 1],
            ],
            Post::class => [
                ...$this->posts(1, 20),
                ['id' => 1001, 'discussion_id' => 2, 'number' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Hello</p></t>'],
            ],
        ]);
    }

    private function posts(int $from, int $to, array $attributes = []): array
    {
        return array_map(
            fn (int $number): array => ['id' => $number, 'discussion_id' => 1, 'number' => $number, 'user_id' => 1, 'type' => 'comment', 'content' => "<t><p>Post $number</p></t>", ...$attributes],
            range($from, $to)
        );
    }

    private function addPosts(int $from, int $to, array $attributes = []): void
    {
        $this->database()->table('posts')->insert(array_map(
            fn (array $post): array => [...$post, 'created_at' => '2020-01-01 00:00:00'],
            $this->posts($from, $to, $attributes)
        ));
    }

    private function get(string $path, ?int $page = null, ?int $actor = null): ResponseInterface
    {
        return $this->send(
            $this->request('GET', $path, $actor ? ['authenticatedAs' => $actor] : [])
                ->withQueryParams($page ? ['page' => $page] : [])
        );
    }

    /**
     * @return array<string, string> link rel => href
     */
    private function links(ResponseInterface $response): array
    {
        preg_match_all('/<link rel="(canonical|prev|next)" href="([^"]*)">/', (string) $response->getBody(), $matches);

        return array_combine($matches[1], $matches[2]);
    }

    /**
     * @return int[] the numbers of the posts the page lists
     */
    private function listedPosts(ResponseInterface $response): array
    {
        preg_match_all('/<p>Post (\d+)<\/p>/', (string) $response->getBody(), $matches);

        return array_map('intval', $matches[1]);
    }

    public static function pagesWithContent(): array
    {
        return [
            'index' => ['/'],
            'all' => ['/all'],
            'index page 1' => ['/all', 1],
            'discussion' => ['/d/1'],
            'discussion page 1' => ['/d/1', 1],
            'posts' => ['/posts'],
        ];
    }

    #[Test]
    #[DataProvider('pagesWithContent')]
    public function pages_with_content_are_found(string $path, ?int $page = null)
    {
        $this->assertEquals(200, $this->get($path, $page)->getStatusCode());
    }

    public static function pagesPastTheEnd(): array
    {
        return [
            'index' => ['/', 2],
            'all' => ['/all', 2],
            'all far out' => ['/all', 5000],
            'discussion' => ['/d/1', 2],
            'discussion far out' => ['/d/1', 5000],
            'a post link with a page' => ['/d/1/1', 2],
            'a later post link with a page' => ['/d/1/20', 5000],
            'posts' => ['/posts', 3],
        ];
    }

    #[Test]
    #[DataProvider('pagesPastTheEnd')]
    public function pages_past_the_end_are_not_found(string $path, int $page)
    {
        $this->assertEquals(404, $this->get($path, $page)->getStatusCode());
    }

    #[Test]
    public function a_full_last_page_does_not_link_to_a_next_page()
    {
        $response = $this->get('/d/1');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('next', $this->links($response));
    }

    #[Test]
    public function a_page_with_more_after_it_links_to_the_next_page()
    {
        $this->addPosts(21, 21);

        $links = $this->links($this->get('/d/1'));

        $this->assertMatchesRegularExpression('/\/d\/1-[^"?]*\?page=2$/', $links['next']);
    }

    #[Test]
    public function a_link_to_the_last_post_of_a_full_last_page_shows_that_page()
    {
        $response = $this->get('/d/1/20');

        $this->assertEquals(200, $response->getStatusCode());

        $links = $this->links($response);

        $this->assertMatchesRegularExpression('/\/d\/1-[^"?]*$/', $links['canonical']);
        $this->assertArrayNotHasKey('prev', $links);
        $this->assertArrayNotHasKey('next', $links);
    }

    #[Test]
    public function a_post_number_past_the_last_post_points_at_the_last_page()
    {
        $this->addPosts(21, 30);

        $response = $this->get('/d/1/100');

        $this->assertEquals(200, $response->getStatusCode());

        $links = $this->links($response);

        $this->assertMatchesRegularExpression('/\?page=2$/', $links['canonical']);
        $this->assertArrayNotHasKey('next', $links);
        $this->assertEquals(range(21, 30), $this->listedPosts($response));
    }

    #[Test]
    public function a_post_link_does_not_link_to_a_next_page_that_is_not_there()
    {
        $this->addPosts(21, 35);

        $links = $this->links($this->get('/d/1/21'));

        $this->assertMatchesRegularExpression('/\?page=2$/', $links['canonical']);
        $this->assertArrayNotHasKey('next', $links);
    }

    #[Test]
    public function a_post_link_links_to_a_next_page_that_is_there()
    {
        $this->addPosts(21, 45);

        $response = $this->get('/d/1/39');
        $links = $this->links($response);

        $this->assertMatchesRegularExpression('/\?page=3$/', $links['next']);
        $this->assertEquals(200, $this->get('/d/1', 3)->getStatusCode());
    }

    #[Test]
    public function a_link_to_the_last_post_of_a_page_shows_that_page()
    {
        $this->addPosts(21, 30);

        $response = $this->get('/d/1/20');
        $links = $this->links($response);

        $this->assertMatchesRegularExpression('/\/d\/1-[^"?]*$/', $links['canonical']);
        $this->assertArrayNotHasKey('prev', $links);
        $this->assertMatchesRegularExpression('/\?page=2$/', $links['next']);
        $this->assertEquals(range(1, 20), $this->listedPosts($response));
    }

    #[Test]
    public function a_post_link_lists_the_posts_of_the_page_it_shows()
    {
        $this->addPosts(21, 30);

        $response = $this->get('/d/1/25');
        $links = $this->links($response);

        $this->assertMatchesRegularExpression('/\?page=2$/', $links['canonical']);
        $this->assertArrayHasKey('prev', $links);
        $this->assertEquals(range(21, 30), $this->listedPosts($response));
    }

    public static function postLinksWithAnotherPage(): array
    {
        return [
            'the first post' => ['/d/1/1'],
            'the last post of the page' => ['/d/1/20'],
        ];
    }

    #[Test]
    #[DataProvider('postLinksWithAnotherPage')]
    public function a_post_link_shows_the_page_of_its_post_over_another_page_in_the_query(string $path)
    {
        $this->addPosts(21, 30);

        $response = $this->get($path, 2);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/\/d\/1-[^"?]*$/', $this->links($response)['canonical']);
        $this->assertEquals(range(1, 20), $this->listedPosts($response));
    }

    #[Test]
    public function a_post_link_shows_the_last_page_when_a_post_is_deleted_after_its_page_was_found()
    {
        $this->addPosts(21, 21);

        $this->app()->getContainer()->instance(PostRepository::class, new class extends PostRepository {
            public function getIndexForNumber(int $discussionId, int $number, ?User $actor = null): int
            {
                $index = parent::getIndexForNumber($discussionId, $number, $actor);

                Post::query()->where('id', 5)->delete();

                return $index;
            }
        });

        $response = $this->get('/d/1/21');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/\/d\/1-[^"?]*$/', $this->links($response)['canonical']);
        $this->assertEquals([...range(1, 4), ...range(6, 21)], $this->listedPosts($response));
    }

    #[Test]
    public function a_post_link_finds_the_page_among_the_posts_the_actor_can_see()
    {
        $this->database()->table('posts')->whereBetween('id', [5, 9])->update(['hidden_at' => '2020-01-02 00:00:00', 'hidden_user_id' => 1]);
        $this->addPosts(21, 30);

        $guestView = $this->get('/d/1/25');

        $this->assertMatchesRegularExpression('/\/d\/1-[^"?]*$/', $this->links($guestView)['canonical']);
        $this->assertEquals([...range(1, 4), ...range(10, 25)], $this->listedPosts($guestView));

        $adminView = $this->get('/d/1/25', null, 1);

        $this->assertMatchesRegularExpression('/\?page=2$/', $this->links($adminView)['canonical']);
    }

    #[Test]
    public function a_link_to_a_post_before_any_the_actor_can_see_shows_the_first_page()
    {
        $this->database()->table('posts')->whereBetween('id', [1, 5])->update(['hidden_at' => '2020-01-02 00:00:00', 'hidden_user_id' => 1]);

        $response = $this->get('/d/1/3');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/\/d\/1-[^"?]*$/', $this->links($response)['canonical']);
        $this->assertEquals(range(6, 20), $this->listedPosts($response));
    }

    #[Test]
    public function pages_count_only_the_posts_the_actor_can_see()
    {
        $this->database()->table('posts')->whereBetween('id', [15, 20])->update(['hidden_at' => '2020-01-02 00:00:00', 'hidden_user_id' => 1]);
        $this->addPosts(21, 25);

        $this->assertEquals(404, $this->get('/d/1', 2)->getStatusCode());
        $this->assertEquals(200, $this->get('/d/1', 2, 1)->getStatusCode());
    }

    #[Test]
    public function a_later_page_of_the_discussion_list_with_discussions_is_found()
    {
        $this->database()->table('discussions')->insert(array_map(
            fn (int $id): array => ['id' => $id, 'title' => "Discussion $id", 'slug' => "discussion-$id", 'user_id' => 1, 'comment_count' => 1, 'created_at' => '2020-01-01 00:00:00', 'last_posted_at' => '2020-01-01 00:00:00'],
            range(3, 25)
        ));

        $this->assertEquals(200, $this->get('/all', 2)->getStatusCode());
        $this->assertEquals(404, $this->get('/all', 3)->getStatusCode());
    }
}
