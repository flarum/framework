<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleted;
use Flarum\Discussion\Event\Deleting;
use Flarum\Extend;
use Flarum\Gdpr\Console\ProcessEraseRequests;
use Flarum\Gdpr\Events\Erased;
use Flarum\Gdpr\Jobs\DeleteEmptyDiscussionsJob;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Search\IndexerInterface;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * Deletion mode removes the user's posts in bulk, so nothing that normally
 * reacts to a post being deleted runs. The discussions they posted in must
 * still be left as if each post had been deleted.
 *
 * @see https://github.com/flarum/framework/issues/5010
 */
class DeletionModeDiscussionsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-gdpr');

        $this->extend((new Extend\Notification())->type(PostSubjectBlueprint::class));

        $this->setting('mail_driver', 'log');
        $this->setting('flarum-gdpr.allow-deletion', true);

        $at = fn (int $minute) => Carbon::parse('2026-01-01 00:00:00')->addMinutes($minute);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'erased', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'erased@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'processErasure', 'group_id' => 4],
            ],
            Discussion::class => [
                // Started by the erased user; others replied.
                ['id' => 1, 'title' => 'Started by them', 'user_id' => 5, 'first_post_id' => 1, 'last_post_id' => 3, 'last_post_number' => 3, 'last_posted_user_id' => 3, 'last_posted_at' => $at(3), 'comment_count' => 3, 'participant_count' => 3, 'created_at' => $at(1)],
                // Started by someone else; the erased user has the last reply.
                ['id' => 2, 'title' => 'Replied to by them', 'user_id' => 2, 'first_post_id' => 4, 'last_post_id' => 5, 'last_post_number' => 2, 'last_posted_user_id' => 5, 'last_posted_at' => $at(5), 'comment_count' => 2, 'participant_count' => 2, 'created_at' => $at(4)],
                // Every post is theirs.
                ['id' => 3, 'title' => 'Only theirs', 'user_id' => 5, 'first_post_id' => 6, 'last_post_id' => 7, 'last_post_number' => 2, 'last_posted_user_id' => 5, 'last_posted_at' => $at(7), 'comment_count' => 2, 'participant_count' => 1, 'created_at' => $at(6)],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 5, 'type' => 'comment', 'content' => '<t><p>Opening</p></t>', 'created_at' => $at(1)],
                ['id' => 2, 'discussion_id' => 1, 'number' => 2, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Reply</p></t>', 'created_at' => $at(2)],
                ['id' => 3, 'discussion_id' => 1, 'number' => 3, 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>Reply</p></t>', 'created_at' => $at(3)],
                ['id' => 4, 'discussion_id' => 2, 'number' => 1, 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Opening</p></t>', 'created_at' => $at(4)],
                ['id' => 5, 'discussion_id' => 2, 'number' => 2, 'user_id' => 5, 'type' => 'comment', 'content' => '<t><p>Reply</p></t>', 'created_at' => $at(5)],
                ['id' => 6, 'discussion_id' => 3, 'number' => 1, 'user_id' => 5, 'type' => 'comment', 'content' => '<t><p>Opening</p></t>', 'created_at' => $at(6)],
                ['id' => 7, 'discussion_id' => 3, 'number' => 2, 'user_id' => 5, 'type' => 'comment', 'content' => '<t><p>Reply</p></t>', 'created_at' => $at(7)],
            ],
            Notification::class => [
                // About the erased user's post.
                ['id' => 1, 'user_id' => 2, 'type' => PostSubjectBlueprint::getType(), 'subject_id' => 5, 'created_at' => $at(5)],
                // About someone else's post.
                ['id' => 2, 'user_id' => 3, 'type' => PostSubjectBlueprint::getType(), 'subject_id' => 2, 'created_at' => $at(2)],
            ],
            Tag::class => [
                ['id' => 1, 'name' => 'General', 'slug' => 'general', 'is_primary' => true, 'position' => 0, 'discussion_count' => 3, 'last_posted_discussion_id' => 3, 'last_posted_user_id' => 5, 'last_posted_at' => $at(7)],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 1],
                ['discussion_id' => 2, 'tag_id' => 1],
                ['discussion_id' => 3, 'tag_id' => 1],
            ],
            'gdpr_erasure' => [
                ['id' => 1, 'user_id' => 5, 'verification_token' => 'abc123', 'status' => 'user_confirmed', 'reason' => 'Forget me', 'created_at' => $at(8), 'user_confirmed_at' => $at(8)],
            ],
        ]);
    }

    protected function erase(): void
    {
        $response = $this->send(
            $this->request('PATCH', '/api/user-erasure-requests/1', [
                'authenticatedAs' => 3,
                'json' => [
                    'data' => [
                        'attributes' => [
                            'processorComment' => 'Done',
                            'processedMode' => ErasureRequest::MODE_DELETION,
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertNull(User::find(5));
    }

    #[Test]
    public function a_discussion_they_started_keeps_the_other_replies_and_starts_at_the_first_of_them()
    {
        $this->erase();

        $discussion = Discussion::findOrFail(1);

        $this->assertEquals(2, $discussion->first_post_id);
        $this->assertEquals(2, $discussion->comment_count);
        $this->assertEquals(2, $discussion->participant_count);
        $this->assertEquals(3, $discussion->last_post_id);
        // Still theirs, not credited to whoever replied first. (Deleting the
        // user empties the column where the database enforces the foreign
        // key, which SQLite does not.)
        $this->assertNotEquals(2, $discussion->user_id);
        $this->assertEquals('2026-01-01 00:01:00', $discussion->created_at->toDateTimeString());
    }

    #[Test]
    public function a_discussion_they_last_replied_to_ends_at_the_reply_before_theirs()
    {
        $this->erase();

        $discussion = Discussion::findOrFail(2);

        $this->assertEquals(1, $discussion->comment_count);
        $this->assertEquals(1, $discussion->participant_count);
        $this->assertEquals(4, $discussion->last_post_id);
        $this->assertEquals(1, $discussion->last_post_number);
        $this->assertEquals(2, $discussion->last_posted_user_id);
        $this->assertEquals('2026-01-01 00:04:00', $discussion->last_posted_at->toDateTimeString());
    }

    #[Test]
    public function a_discussion_left_without_posts_is_deleted()
    {
        $this->erase();

        $this->assertNull(Discussion::find(3));
    }

    #[Test]
    public function notifications_about_their_posts_are_deleted()
    {
        $this->erase();

        $this->assertNull(Notification::find(1));
        $this->assertNotNull(Notification::find(2));
    }

    #[Test]
    public function a_tag_counts_and_shows_only_its_remaining_discussions()
    {
        $this->erase();

        $tag = Tag::findOrFail(1);

        $this->assertEquals(2, $tag->discussion_count);
        $this->assertEquals(2, $tag->last_posted_discussion_id);
        $this->assertEquals(2, $tag->last_posted_user_id);
        $this->assertEquals('2026-01-01 00:04:00', $tag->last_posted_at->toDateTimeString());
    }

    #[Test]
    public function other_peoples_posts_are_kept()
    {
        $this->erase();

        $this->assertEqualsCanonicalizing([2, 3, 4], Post::query()->pluck('id')->all());
    }

    #[Test]
    public function notifications_are_deleted_beyond_the_first_batch()
    {
        $this->app();

        $this->database()->table('notifications')->insert(array_map(
            fn () => ['user_id' => 2, 'type' => PostSubjectBlueprint::getType(), 'subject_id' => 5, 'created_at' => Carbon::now()],
            range(1, 1500)
        ));

        $this->erase();

        $this->assertEquals([2], Notification::query()->pluck('id')->all());
    }

    #[Test]
    public function only_empty_discussions_wait_for_the_queue()
    {
        $this->config('queue', ['driver' => 'database']);

        $container = $this->app()->getContainer();
        $request = ErasureRequest::findOrFail(1);
        $request->forceFill(['status' => ErasureRequest::STATUS_PROCESSING, 'processed_mode' => ErasureRequest::MODE_DELETION, 'processed_by' => 3])->save();

        $queuedDuringErasure = null;
        $container->make('events')->listen('eloquent.deleted: '.User::class, function () use (&$queuedDuringErasure) {
            $queuedDuringErasure = $this->database()->table('queue_jobs')->count();
        });

        $container->call([new ErasureJob($request), 'handle']);

        $this->assertSame(0, $queuedDuringErasure);
        $this->assertEquals(1, $this->database()->table('queue_jobs')->count());
        $this->assertEquals([2, 2, 3], array_values(Discussion::findOrFail(1)->only(['first_post_id', 'comment_count', 'last_post_id'])));
        $this->assertEquals([4, 1, 4], array_values(Discussion::findOrFail(2)->only(['first_post_id', 'comment_count', 'last_post_id'])));

        $this->assertNotNull(Discussion::find(3));
        $this->assertNull(Discussion::query()->whereVisibleTo(User::findOrFail(2))->find(3), 'Members must not see the empty discussion while it waits.');

        $container->make(Worker::class)->runNextJob('flarum', 'default', new WorkerOptions(sleep: 0, maxTries: 1));

        $this->assertNull(Discussion::find(3));

        $tag = Tag::findOrFail(1);
        $this->assertEquals(2, $tag->discussion_count);
        $this->assertEquals(2, $tag->last_posted_discussion_id);
        $this->assertEquals(2, $tag->last_posted_user_id);
    }

    #[Test]
    public function hidden_and_private_replies_are_not_counted()
    {
        $this->app();
        Post::query()->whereKey(3)->update(['hidden_at' => Carbon::now()]);
        $this->database()->table('posts')->insert(['id' => 8, 'discussion_id' => 1, 'number' => 4, 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Private</p></t>', 'is_private' => true, 'created_at' => Carbon::parse('2026-01-01 00:30:00')]);
        // So that the last post has to be found again.
        Discussion::query()->whereKey(1)->update(['last_post_id' => 1]);

        $this->erase();

        $discussion = Discussion::findOrFail(1);
        $this->assertEquals(1, $discussion->comment_count);
        $this->assertEquals(2, $discussion->participant_count, 'Hidden posts count towards participants, as in Discussion::participants().');
        $this->assertEquals(2, $discussion->last_post_id);
    }

    #[Test]
    public function an_empty_discussion_that_cannot_be_deleted_does_not_stop_the_others()
    {
        $container = $this->app()->getContainer();
        $this->database()->table('discussions')->insert(['id' => 4, 'title' => 'Also only theirs', 'slug' => 'also-only-theirs', 'user_id' => 5, 'created_at' => Carbon::now()]);
        $this->database()->table('posts')->insert(['id' => 8, 'discussion_id' => 4, 'number' => 1, 'user_id' => 5, 'type' => 'comment', 'content' => '<t><p>Opening</p></t>', 'created_at' => Carbon::now()]);

        $erased = false;
        $container->make('events')->listen(Erased::class, function () use (&$erased) {
            $erased = true;
        });
        $container->make('events')->listen(Deleting::class, function (Deleting $event) {
            if ($event->discussion->id === 3) {
                throw new RuntimeException('Listener failed.');
            }
        });

        $this->erase();

        $this->assertTrue($erased);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, ErasureRequest::findOrFail(1)->status);
        $this->assertNotNull(Discussion::find(3));
        $this->assertNull(Discussion::find(4));
    }

    #[Test]
    public function a_discussion_that_could_not_be_deleted_is_tried_again()
    {
        $container = $this->app()->getContainer();
        $this->emptyDiscussions();

        $failures = 0;
        $container->make('events')->listen(Deleted::class, function (Deleted $event) use (&$failures) {
            if ($event->discussion->id === 3 && $failures++ === 0) {
                throw new RuntimeException('Lock wait timeout exceeded');
            }
        });

        $container->call([new DeleteEmptyDiscussionsJob([3, 4]), 'handle']);

        $this->assertEquals(2, $failures);
        $this->assertEquals([1, 2], Discussion::query()->orderBy('id')->pluck('id')->all());
        $this->assertEquals(2, Tag::findOrFail(1)->discussion_count, 'The failed attempt must not be counted.');
    }

    #[Test]
    public function a_job_that_deletes_nothing_fails()
    {
        $container = $this->app()->getContainer();
        $this->emptyDiscussions();
        $container->make('events')->listen(Deleting::class, fn () => throw new RuntimeException('Listener failed.'));

        $this->expectExceptionMessage('Listener failed.');

        $container->call([new DeleteEmptyDiscussionsJob([3, 4]), 'handle']);
    }

    #[Test]
    public function the_next_job_continues_when_the_time_is_up()
    {
        $this->config('queue', ['driver' => 'database']);
        $container = $this->app()->getContainer();
        $this->emptyDiscussions();
        $actorIds = [];
        $container->make('events')->listen(Deleted::class, function (Deleted $event) use (&$actorIds) {
            $actorIds[] = $event->actor?->id;
        });

        DeleteEmptyDiscussionsJob::$secondsPerJob = 0;

        try {
            $container->call([new DeleteEmptyDiscussionsJob([3, 4], 3), 'handle']);

            $this->assertNull(Discussion::find(3));
            $this->assertNotNull(Discussion::find(4));

            $container->make(Worker::class)->runNextJob('flarum', 'default', new WorkerOptions(sleep: 0, maxTries: 1));
        } finally {
            DeleteEmptyDiscussionsJob::$secondsPerJob = 20;
        }

        $this->assertNull(Discussion::find(4));
        $this->assertEquals([3, 3], $actorIds);
        $this->assertEquals(0, $this->database()->table('queue_jobs')->count());
    }

    #[Test]
    public function listeners_can_tell_who_could_see_a_discussion_that_is_deleted()
    {
        $visible = null;
        $this->app()->getContainer()->make('events')->listen('eloquent.deleting: '.Discussion::class, function (Discussion $discussion) use (&$visible) {
            $visible = Discussion::query()->whereVisibleTo(new Guest())->whereKey($discussion->id)->exists();
        });

        $this->erase();

        $this->assertTrue($visible);
    }

    #[Test]
    public function the_erasure_is_announced_before_the_empty_discussions_are_deleted()
    {
        $order = [];
        $events = $this->app()->getContainer()->make('events');
        $events->listen(Erased::class, function () use (&$order) {
            $order[] = 'erased';
        });
        $events->listen(Deleted::class, function () use (&$order) {
            $order[] = 'discussion deleted';
        });

        $this->erase();

        $this->assertSame(['erased', 'discussion deleted'], $order);
    }

    #[Test]
    public function remaining_discussions_are_indexed_again_for_search()
    {
        $this->extend((new Extend\SearchIndex())->indexer(Discussion::class, RecordingIndexer::class));
        RecordingIndexer::$saved = [];

        $this->erase();

        $this->assertEqualsCanonicalizing([[1, 2, 2], [2, 1, 2]], RecordingIndexer::$saved);
    }

    /**
     * Discussions 3 and 4 as an erasure leaves them until they are deleted.
     */
    protected function emptyDiscussions(): void
    {
        $this->database()->table('discussions')->insert(['id' => 4, 'title' => 'Also only theirs', 'slug' => 'also-only-theirs', 'user_id' => 5, 'created_at' => Carbon::now()]);
        Post::query()->where('discussion_id', 3)->delete();
        Discussion::query()->whereKey(3)->update(['comment_count' => 0, 'first_post_id' => null]);
    }

    #[Test]
    public function a_discussion_replied_to_before_its_job_runs_is_kept()
    {
        $container = $this->app()->getContainer();

        Discussion::query()->whereKey(1)->update(['first_post_id' => null]);

        $container->call([new DeleteEmptyDiscussionsJob([1, 3, 999]), 'handle']);

        $this->assertEquals(1, Discussion::findOrFail(1)->first_post_id);
        $this->assertNotNull(Discussion::find(3));
    }

    #[Test]
    public function discussions_deleted_by_the_scheduled_task_have_no_actor()
    {
        $this->setting('flarum-gdpr.default-erasure', ErasureRequest::MODE_DELETION);

        $container = $this->app()->getContainer();
        $actors = [];
        $container->make('events')->listen(Deleting::class, function (Deleting $event) use (&$actors) {
            $actors['deleting'] = $event->actor->isGuest();
        });
        $container->make('events')->listen(Deleted::class, function (Deleted $event) use (&$actors) {
            $actors['deleted'] = $event->actor;
        });

        $container->call([new ProcessEraseRequests(), 'handle']);

        $this->assertNull(Discussion::find(3));
        $this->assertSame(['deleting' => true, 'deleted' => null], $actors);
    }

    #[Test]
    public function discussions_deleted_by_a_moderator_have_them_as_actor()
    {
        $actorId = null;
        $this->app()->getContainer()->make('events')->listen(Deleted::class, function (Deleted $event) use (&$actorId) {
            $actorId = $event->actor?->id;
        });

        $this->erase();

        $this->assertEquals(3, $actorId);
    }
}

class RecordingIndexer implements IndexerInterface
{
    /** @var array<array{int, int, int}> Discussion ID, comment count, models in the job. */
    public static array $saved = [];

    public static function index(): string
    {
        return 'discussions';
    }

    public function save(array $models): void
    {
        foreach ($models as $model) {
            self::$saved[] = [$model->id, $model->comment_count, count($models)];
        }
    }

    public function delete(array $models): void
    {
    }

    public function build(): void
    {
    }

    public function flush(): void
    {
    }
}

class PostSubjectBlueprint implements BlueprintInterface
{
    public function __construct(public Post $post)
    {
    }

    public function getFromUser(): ?User
    {
        return null;
    }

    public function getSubject(): ?AbstractModel
    {
        return $this->post;
    }

    public function getData(): mixed
    {
        return null;
    }

    public static function getType(): string
    {
        return 'gdprTestPostNotification';
    }

    public static function getSubjectModel(): string
    {
        return Post::class;
    }
}
