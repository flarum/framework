<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Sticky\tests\integration\api;

use Carbon\Carbon;
use Flarum\Api\Endpoint\Index;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * All Discussions, with more stickied discussions than fit on a page.
 */
class StickyPaginationTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const int PAGE_SIZE = 5;

    private const array STICKY = [1, 2, 3, 4, 5, 6, 7, 8, 15];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-sticky');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'reader', 'email' => 'reader@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'marker', 'email' => 'marker@machine.local', 'is_email_confirmed' => 1, 'marked_all_as_read_at' => $this->postedAt(4)],
                ['id' => 5, 'username' => 'caughtup', 'email' => 'caughtup@machine.local', 'is_email_confirmed' => 1, 'marked_all_as_read_at' => $this->postedAt(20)],
            ],
            Discussion::class => array_map($this->discussion(...), range(1, 20)),
            // The reader has read every stickied discussion but 8, and 3 has a new reply since.
            'discussion_user' => array_map(
                fn (int $id): array => ['discussion_id' => $id, 'user_id' => 3, 'last_read_post_number' => $id === 3 ? 1 : 2],
                array_values(array_diff(self::STICKY, [8]))
            ),
        ]);
    }

    private function postedAt(int $id): Carbon
    {
        return Carbon::parse('2026-01-01 12:00:00')->addMinutes($id);
    }

    /**
     * A different count for each of the 20 discussions, in an order no other column has.
     */
    private function commentCount(int $id): int
    {
        return $id * 7 % 20 + 1;
    }

    private function discussion(int $id): array
    {
        return [
            'id' => $id,
            'title' => "Discussion $id",
            'created_at' => $this->postedAt($id),
            'last_posted_at' => $this->postedAt($id),
            'user_id' => 1,
            'comment_count' => $this->commentCount($id),
            'last_post_number' => 2,
            'is_sticky' => in_array($id, self::STICKY),
        ];
    }

    /**
     * @return array<int[]> The discussion IDs on each page.
     */
    private function pages(?int $actorId): array
    {
        $pages = [];

        do {
            $response = $this->send(
                $this->request('GET', '/api/discussions', array_filter(['authenticatedAs' => $actorId]))
                    ->withQueryParams(['page' => ['offset' => count($pages) * self::PAGE_SIZE, 'limit' => self::PAGE_SIZE]])
            );

            $body = $response->getBody()->getContents();

            $this->assertEquals(200, $response->getStatusCode(), $body);

            $page = json_decode($body, true);
            $pages[] = array_map(intval(...), Arr::pluck($page['data'], 'id'));
        } while (isset($page['links']['next']) && count($pages) < 10);

        return $pages;
    }

    private function defaultSort(string $sort): void
    {
        $this->extend(
            (new Extend\ApiResource(DiscussionResource::class))
                ->endpoint(Index::class, fn (Index $endpoint): Index => $endpoint->defaultSort($sort))
        );
    }

    /**
     * @param int[] $unreadSticky In the order of the list.
     * @param int[] $list Every discussion, as the list orders them without pinning.
     */
    private function assertPages(?int $actorId, array $unreadSticky, array $list): void
    {
        $expected = [...$unreadSticky, ...array_diff($list, $unreadSticky)];

        $this->assertSame(array_chunk($expected, self::PAGE_SIZE), $this->pages($actorId));
    }

    #[Test]
    #[DataProvider('readersProvider')]
    public function every_discussion_is_on_one_page_with_unread_sticky_first(?int $actorId, array $unreadSticky)
    {
        $this->assertPages($actorId, $unreadSticky, range(20, 1));
    }

    public static function readersProvider(): array
    {
        return [
            'guest' => [null, [15, 8, 7, 6, 5, 4, 3, 2, 1]],
            'member who has read none' => [2, [15, 8, 7, 6, 5, 4, 3, 2, 1]],
            'member who has read most' => [3, [8, 3]],
            'member who marked all as read before the newest' => [4, [15, 8, 7, 6, 5]],
            'member who marked all as read since' => [5, []],
        ];
    }

    #[Test]
    #[DataProvider('directionsProvider')]
    public function discussions_last_posted_in_the_same_second_are_each_on_one_page(string $sort, array $unreadSticky, array $list)
    {
        $this->defaultSort($sort);
        $this->database()->table('discussions')->update(['last_posted_at' => $this->postedAt(20)]);

        $this->assertPages(3, $unreadSticky, $list);
    }

    public static function directionsProvider(): array
    {
        return [
            'newest first' => ['-lastPostedAt', [8, 3], range(20, 1)],
            'oldest first' => ['lastPostedAt', [3, 8], range(1, 20)],
        ];
    }

    #[Test]
    public function a_custom_default_sort_orders_the_sticky_discussions_too()
    {
        $this->defaultSort('-commentCount');

        $byCommentCount = fn (int $a, int $b): int => $this->commentCount($b) <=> $this->commentCount($a);
        $sticky = self::STICKY;
        $list = range(1, 20);
        usort($sticky, $byCommentCount);
        usort($list, $byCommentCount);

        $this->assertPages(null, $sticky, $list);
    }

    #[Test]
    public function a_sticky_discussion_without_a_last_post_is_not_pinned()
    {
        $this->defaultSort('-commentCount');
        $this->database()->table('discussions')->where('id', 20)->update(['is_sticky' => true, 'last_posted_at' => null]);

        // 20 has the lowest comment count.
        $pages = $this->pages(5);

        $this->assertSame(20, array_last(array_merge(...$pages)));
        $this->assertCount(20, array_unique(array_merge(...$pages)));
    }
}
