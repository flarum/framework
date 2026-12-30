<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Likes\Tests\integration\api\discussions;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ListDiscussionsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-likes');

        $users = [$this->normalUser()];
        $discussions = [];
        $posts = [];
        $likes = [];
        $now = Carbon::now();

        // Distinct likers on each post expose per-post and per-liker queries to the N+1 detector.
        foreach (range(1, 8) as $discussionId) {
            $firstPostId = 2 * $discussionId - 1;
            $lastPostId = $firstPostId + 1;

            $discussions[] = [
                'id' => $discussionId,
                'title' => "Discussion $discussionId",
                'created_at' => $now,
                'last_posted_at' => $now,
                'user_id' => 1,
                'first_post_id' => $firstPostId,
                'last_post_id' => $lastPostId,
                'last_post_number' => 2,
                'comment_count' => 2,
            ];

            foreach ([$firstPostId, $lastPostId] as $index => $postId) {
                $posts[] = [
                    'id' => $postId,
                    'discussion_id' => $discussionId,
                    'number' => $index + 1,
                    'created_at' => $now,
                    'user_id' => 1,
                    'type' => 'comment',
                    'content' => '<t><p>Post</p></t>',
                ];

                foreach (range(10 * $postId, 10 * $postId + 4) as $userId) {
                    $users[] = ['id' => $userId, 'username' => "liker$userId", 'email' => "liker$userId@machine.local", 'is_email_confirmed' => 1];
                    $likes[] = ['user_id' => $userId, 'post_id' => $postId, 'created_at' => $now];
                }

                $likes[] = ['user_id' => 2, 'post_id' => $postId, 'created_at' => $now->copy()->addMinute()];
            }
        }

        $this->prepareDatabase([
            Discussion::class => $discussions,
            Post::class => $posts,
            User::class => $users,
            'post_likes' => $likes,
        ]);
    }

    private function listDiscussions(array $queryParams = [])
    {
        return $this->send(
            $this->request('GET', '/api/discussions', ['authenticatedAs' => 2])
                ->withQueryParams($queryParams)
        );
    }

    private function includedTypes(string $body): array
    {
        return array_column(json_decode($body, true)['included'] ?? [], 'type');
    }

    #[Test]
    public function index_does_not_default_include_posts_or_their_likes()
    {
        // The discussion list UI never renders firstPost/lastPost likes, so the
        // Index endpoint should not pay to serialize those posts (and their
        // likers) by default. See flarum/framework#4788.
        $response = $this->listDiscussions();

        $this->assertEquals(200, $response->getStatusCode());

        $this->assertNotContains('posts', $this->includedTypes((string) $response->getBody()));
    }

    #[Test]
    public function index_loads_only_the_like_counts_when_posts_are_included_without_likes(): void
    {
        $this->app();
        $database = $this->database();
        $database->enableQueryLog();

        try {
            $response = $this->listDiscussions(['include' => 'firstPost,lastPost']);
            $likerQueries = collect($database->getQueryLog())->pluck('query')->filter(
                fn (string $sql): bool => str_contains($sql, 'post_likes') && ! str_contains(strtolower($sql), 'count(')
            );
        } finally {
            $database->disableQueryLog();
        }

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $document = json_decode((string) $response->getBody(), true);
        $posts = collect($document['included'])->where('type', 'posts');
        $this->assertCount(16, $posts);
        $this->assertEmpty($likerQueries, $likerQueries->implode("\n"));

        foreach ($posts as $post) {
            $this->assertSame(6, $post['attributes']['likesCount']);
            $this->assertArrayNotHasKey('likes', $post['relationships']);
        }
    }

    public static function postIncludes(): array
    {
        return [
            'first post' => ['firstPost.likes', 8],
            'last post' => ['lastPost.likes', 8],
            'first and last posts' => ['firstPost.likes,lastPost.likes', 16],
            'likers and their groups' => ['firstPost.likes.groups,lastPost.likes.groups', 16],
        ];
    }

    #[Test]
    #[DataProvider('postIncludes')]
    public function index_limits_explicitly_included_post_likes(string $include, int $postCount): void
    {
        $response = $this->listDiscussions(['include' => $include]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $document = json_decode((string) $response->getBody(), true);
        $posts = collect($document['included'])->where('type', 'posts');

        $this->assertCount($postCount, $posts);

        foreach ($posts as $post) {
            $this->assertSame(6, $post['attributes']['likesCount']);
            $firstLikerId = 10 * (int) $post['id'];

            $this->assertSame(
                ['2', (string) $firstLikerId, (string) ($firstLikerId + 1), (string) ($firstLikerId + 2)],
                array_column($post['relationships']['likes']['data'], 'id'),
            );
        }
    }
}
