<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Tests\integration\api\discussions;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleted;
use Flarum\Discussion\Event\Hidden;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\Test;

class TagDiscussionCountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags');

        $dayAgo = Carbon::now()->subDay();

        $this->prepareDatabase([
            Tag::class => [
                ['id' => 1, 'name' => 'Primary 1', 'slug' => 'primary-1', 'is_primary' => true, 'position' => 0, 'parent_id' => null, 'discussion_count' => 1, 'last_posted_at' => $dayAgo, 'last_posted_discussion_id' => 1, 'last_posted_user_id' => 1],
                ['id' => 2, 'name' => 'Primary 2', 'slug' => 'primary-2', 'is_primary' => true, 'position' => 1, 'parent_id' => null, 'discussion_count' => 1, 'last_posted_at' => $dayAgo, 'last_posted_discussion_id' => 3, 'last_posted_user_id' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Visible in tag 1', 'user_id' => 1, 'first_post_id' => 1, 'last_post_id' => 1, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => $dayAgo, 'last_posted_at' => $dayAgo, 'last_posted_user_id' => 1],
                ['id' => 2, 'title' => 'Hidden in tag 1', 'user_id' => 1, 'first_post_id' => 2, 'last_post_id' => 2, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => $dayAgo, 'last_posted_at' => Carbon::now(), 'last_posted_user_id' => 1, 'hidden_at' => Carbon::now(), 'hidden_user_id' => 1],
                ['id' => 3, 'title' => 'Visible in tag 2', 'user_id' => 1, 'first_post_id' => 3, 'last_post_id' => 3, 'last_post_number' => 1, 'comment_count' => 1, 'created_at' => $dayAgo, 'last_posted_at' => $dayAgo, 'last_posted_user_id' => 1],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Text</p></t>'],
                ['id' => 2, 'number' => 1, 'discussion_id' => 2, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Text</p></t>'],
                ['id' => 3, 'number' => 1, 'discussion_id' => 3, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Text</p></t>'],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
                ['discussion_id' => 2, 'tag_id' => 1],
                ['discussion_id' => 3, 'tag_id' => 2],
            ],
        ]);
    }

    #[Test]
    public function retagging_a_visible_discussion_moves_it_to_the_new_tag_count()
    {
        $this->retagDiscussion(1, [2]);

        $this->assertDiscussionCounts([1 => 0, 2 => 2]);
    }

    #[Test]
    public function retagging_a_hidden_discussion_does_not_change_tag_counts()
    {
        $this->retagDiscussion(2, [2]);

        $this->assertDiscussionCounts([1 => 1, 2 => 1]);
    }

    #[Test]
    public function hiding_and_retagging_a_discussion_in_one_request_only_removes_it_from_the_old_tag_count()
    {
        $this->retagDiscussion(1, [2], ['isHidden' => true]);

        $this->assertDiscussionCounts([1 => 0, 2 => 1]);
    }

    #[Test]
    public function hiding_a_discussion_and_moving_it_to_an_empty_tag_in_one_request_leaves_that_tag_empty()
    {
        $this->app();
        Tag::query()->whereKey(2)->update(['discussion_count' => 0]);

        $this->retagDiscussion(1, [2], ['isHidden' => true]);

        $this->assertDiscussionCounts([1 => 0, 2 => 0]);
    }

    #[Test]
    public function restoring_and_retagging_a_discussion_in_one_request_only_adds_it_to_the_new_tag_count()
    {
        $this->retagDiscussion(2, [2], ['isHidden' => false]);

        $this->assertDiscussionCounts([1 => 1, 2 => 2]);
    }

    #[Test]
    public function restoring_and_retagging_a_discussion_in_one_request_does_not_make_it_the_old_tag_last_posted_discussion()
    {
        $this->retagDiscussion(2, [2], ['isHidden' => false]);

        $this->assertEquals(1, Tag::query()->findOrFail(1)->last_posted_discussion_id);
        $this->assertEquals(2, Tag::query()->findOrFail(2)->last_posted_discussion_id);
    }

    // Deleting a discussion also deletes its rows in discussion_tag, through a
    // foreign key cascade. Its tags must still be known afterwards, when the
    // count is updated, even if nothing had loaded them before the deletion.

    #[Test]
    public function deleting_a_discussion_removes_it_from_the_tag_count()
    {
        $this->deleteAndDispatch(Discussion::class, 1);

        $this->assertDiscussionCounts([1 => 0, 2 => 1]);
    }

    #[Test]
    public function deleting_the_last_post_of_a_discussion_removes_the_discussion_from_the_tag_count()
    {
        $this->deleteAndDispatch(Post::class, 3);

        $this->assertNull(Discussion::find(3));
        $this->assertDiscussionCounts([1 => 1, 2 => 0]);
    }

    #[Test]
    public function post_deletion_events_with_stale_discussions_count_the_removal_once(): void
    {
        $this->prepareDatabase([
            Post::class => [
                ['id' => 4, 'number' => 2, 'discussion_id' => 3, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Reply</p></t>'],
            ],
        ]);

        $events = $this->app()->getContainer()->make(Dispatcher::class);
        Discussion::findOrFail(1)->tags()->attach(2);
        Tag::query()->whereKey(2)->increment('discussion_count');

        $deletions = [];
        $events->listen(Deleted::class, function (Deleted $event) use (&$deletions): void {
            $deletions[] = $event->discussion->id;
        });

        $first = Post::with('discussion')->findOrFail(3);
        $reply = Post::with('discussion')->findOrFail(4);
        $first->delete();
        $reply->delete();

        foreach ([...$first->releaseEvents(), ...$reply->releaseEvents()] as $event) {
            $events->dispatch($event);
        }

        $this->assertEquals([3], $deletions);
        $this->assertDiscussionCounts([1 => 1, 2 => 1]);
    }

    #[Test]
    public function deleting_a_hidden_discussion_does_not_change_tag_counts()
    {
        $this->deleteAndDispatch(Discussion::class, 2);

        $this->assertDiscussionCounts([1 => 1, 2 => 1]);
    }

    /**
     * @param class-string<Discussion|Post> $class
     */
    private function deleteAndDispatch(string $class, int $id): void
    {
        $events = $this->app()->getContainer()->make(Dispatcher::class);

        $model = $class::findOrFail($id);
        $model->delete();

        foreach ($model->releaseEvents() as $event) {
            $events->dispatch($event);
        }
    }

    private function retagDiscussion(int $discussionId, array $tagIds, array $attributes = []): void
    {
        $data = [
            'relationships' => [
                'tags' => [
                    'data' => array_map(fn (int $id): array => ['type' => 'tags', 'id' => $id], $tagIds),
                ],
            ],
        ];

        if ($attributes !== []) {
            $data['attributes'] = $attributes;
        }

        $response = $this->send(
            $this->request('PATCH', "/api/discussions/$discussionId", [
                'authenticatedAs' => 1,
                'json' => ['data' => $data],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * Updating a tag inside the transaction that creates the discussion would
     * deadlock two members starting discussions in that tag.
     */
    #[Test]
    public function a_new_discussion_updates_its_tag_once_its_transaction_has_committed()
    {
        $db = $this->database();
        $outside = $db->transactionLevel();
        $levels = [];

        $db->listen(function (QueryExecuted $query) use ($db, &$levels): void {
            if (preg_match('/^update ["`]\w*tags["`]/i', $query->sql)) {
                $levels[] = $db->transactionLevel();
            }
        });

        $response = $this->send(
            $this->request('POST', '/api/discussions', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'discussions',
                        'attributes' => ['title' => 'New', 'content' => 'First post'],
                        'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]],
                    ],
                ],
            ])
        );

        $body = (string) $response->getBody();
        $this->assertEquals(201, $response->getStatusCode(), $body);

        $this->assertNotEmpty($levels);
        $this->assertSame([$outside], array_values(array_unique($levels)));

        $this->assertDiscussionCounts([1 => 2, 2 => 1]);
        $this->assertEquals(json_decode($body, true)['data']['id'], Tag::find(1)->last_posted_discussion_id);
    }

    #[Test]
    public function a_count_changed_meanwhile_is_not_overwritten()
    {
        $this->app();

        $discussion = Discussion::find(1);
        $discussion->load('tags');

        Tag::query()->whereKey(1)->update(['discussion_count' => 7]);

        $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new Hidden($discussion));

        $this->assertDiscussionCounts([1 => 6, 2 => 1]);
    }

    #[Test]
    public function a_count_already_at_zero_stays_there()
    {
        $this->app();

        Tag::query()->whereKey(1)->update(['discussion_count' => 0]);

        $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new Hidden(Discussion::find(1)));

        $this->assertDiscussionCounts([1 => 0]);
    }

    /**
     * @param array<int, int> $expected tag id => discussion count
     */
    private function assertDiscussionCounts(array $expected): void
    {
        $actual = Tag::query()
            ->whereIn('id', array_keys($expected))
            ->pluck('discussion_count', 'id')
            ->map(fn ($count): int => (int) $count)
            ->all();

        ksort($actual);

        $this->assertSame($expected, $actual);
    }
}
