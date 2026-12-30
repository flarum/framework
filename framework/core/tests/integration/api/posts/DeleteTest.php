<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\posts;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Api\Resource\PostResource;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleted;
use Flarum\Discussion\UserState;
use Flarum\Http\RequestUtil;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tobyz\JsonApiServer\Exception\ConflictException;
use Tobyz\JsonApiServer\JsonApi;

class DeleteTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                [...$this->normalUser(), 'discussion_count' => 2],
                ['id' => 3, 'username' => 'acme', 'email' => 'acme@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'acme2', 'email' => 'acme2@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                ['id' => 3, 'title' => __CLASS__, 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 5, 'comment_count' => 5, 'last_post_number' => 5, 'last_post_id' => 10],
            ],
            Post::class => [
                ['id' => 5, 'discussion_id' => 3, 'created_at' => Carbon::createFromDate(1975, 5, 21)->addMinutes(2)->toDateTimeString(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>', 'number' => 1],
                ['id' => 6, 'discussion_id' => 3, 'created_at' => Carbon::createFromDate(1975, 5, 21)->addMinutes(3)->toDateTimeString(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>', 'number' => 2],
                ['id' => 7, 'discussion_id' => 3, 'created_at' => Carbon::createFromDate(1975, 5, 21)->addMinutes(4)->toDateTimeString(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>', 'number' => 3],
                ['id' => 8, 'discussion_id' => 3, 'created_at' => Carbon::createFromDate(1975, 5, 21)->addMinutes(5)->toDateTimeString(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>', 'number' => 4],
                ['id' => 9, 'discussion_id' => 3, 'created_at' => Carbon::createFromDate(1975, 5, 21)->addMinutes(6)->toDateTimeString(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>', 'number' => 5],
                ['id' => 10, 'discussion_id' => 3, 'created_at' => Carbon::createFromDate(1975, 5, 21)->addMinutes(7)->toDateTimeString(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>', 'number' => 6],
            ],
            'discussion_user' => [
                ['discussion_id' => 3, 'user_id' => 2, 'last_read_post_number' => 6],
                ['discussion_id' => 3, 'user_id' => 4, 'last_read_post_number' => 3],
            ]
        ]);
    }

    #[Test]
    public function deleting_the_only_post_dispatches_discussion_deleted_with_the_actor(): void
    {
        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 4, 'title' => 'Single post', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 11, 'comment_count' => 1, 'last_post_number' => 1, 'last_post_id' => 11],
            ],
            Post::class => [
                ['id' => 11, 'discussion_id' => 4, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Only post</p></t>', 'number' => 1],
            ],
        ]);

        $events = [];
        $this->app()->getContainer()->make(Dispatcher::class)->listen(Deleted::class, function (Deleted $event) use (&$events): void {
            $events[] = $event;
        });

        $response = $this->send(
            $this->request('DELETE', '/api/posts/11', ['authenticatedAs' => 1])
        );

        $this->assertSame(204, $response->getStatusCode());
        $this->assertNull(Discussion::find(4));
        $this->assertCount(1, $events);
        $this->assertEquals(4, $events[0]->discussion->id);
        $this->assertEquals(1, $events[0]->actor?->id);
        $this->assertEquals(1, User::findOrFail(2)->discussion_count);
    }

    #[Test]
    public function deleting_the_latest_reply_refreshes_metadata_when_its_foreign_key_is_cleared(): void
    {
        $dispatcher = $this->app()->getContainer()->make(Dispatcher::class);
        $reply = Post::findOrFail(10);
        $reply->delete();
        Discussion::query()->whereKey(3)->update(['last_post_id' => null]);

        foreach ($reply->releaseEvents() as $event) {
            $dispatcher->dispatch($event);
        }

        $discussion = Discussion::findOrFail(3);
        $this->assertEquals(9, $discussion->last_post_id);
        $this->assertEquals(5, $discussion->last_post_number);
    }

    #[Test]
    public function a_stale_delete_reports_a_conflict_if_the_post_has_moved(): void
    {
        $this->prepareDatabase([
            Discussion::class => [['id' => 4, 'title' => 'Destination', 'created_at' => Carbon::now(), 'user_id' => 2]],
        ]);

        $container = $this->app()->getContainer();
        $post = Post::with('discussion')->findOrFail(10);
        Post::query()->whereKey(10)->update(['discussion_id' => 4]);

        $request = RequestUtil::withActor($this->request('DELETE', '/api/posts/10'), User::findOrFail(1));
        $context = new Context(new JsonApi(), $request);

        $this->expectException(ConflictException::class);
        $container->make(PostResource::class)->deleteAction($post, $context);
    }

    #[Test]
    #[DataProvider('deleteLastPostsProvider')]
    public function deleting_last_posts_syncs_discussion_state_for_other_users(array $postIds, int $newLastReadNumber, int $userId)
    {
        // Delete the last post.
        foreach ($postIds as $postId) {
            $this->send(
                $this->request('DELETE', '/api/posts/'.$postId, ['authenticatedAs' => 1])
            );
        }

        // User 2 should now have last_read_post_number set to the new last one
        $this->assertEquals(
            $newLastReadNumber,
            UserState::query()
                ->where('discussion_id', 3)
                ->where('user_id', $userId)
                ->first()
                ->last_read_post_number
        );
    }

    public static function deleteLastPostsProvider(): array
    {
        return [
            // User 2
            [[10], 5, 2],
            [[9, 10], 4, 2],
            [[10, 9, 8], 3, 2],
            [[8, 9, 10], 3, 2],
            [[7, 8, 9, 10], 2, 2],

            // User 4
            [[10], 3, 4],
            [[9, 10], 3, 4],
            [[10, 9, 8], 3, 4],
            [[8, 9, 10], 3, 4],
            [[10, 9, 8, 7], 2, 4],
            [[7, 8, 9, 10], 2, 4],
        ];
    }
}
