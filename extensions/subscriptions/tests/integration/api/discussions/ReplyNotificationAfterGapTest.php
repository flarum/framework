<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Subscriptions\tests\integration\api\discussions;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Notification\Notification;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Posted;
use Flarum\Post\Event\Saving;
use Flarum\Post\Post;
use Flarum\Subscriptions\Job\SendReplyNotification;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;

/**
 * Event posts, hidden replies and replies held for approval take post numbers
 * too, so the numbers of two visible replies can be any distance apart.
 */
class ReplyNotificationAfterGapTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const int FOLLOWER = 2;
    private const int FOLLOWER_OF_EVERY_REPLY = 3;
    private const int REPLIER = 4;
    private const int HELD_REPLIER = 5;
    private const int MODERATOR = 6;

    private int $renames = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-approval', 'flarum-subscriptions');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'every', 'email' => 'every@machine.local', 'is_email_confirmed' => 1, 'preferences' => json_encode(['flarum-subscriptions.notify_for_all_posts' => true, 'notify_newPost_email' => false])],
                ['id' => 4, 'username' => 'replier', 'email' => 'replier@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'held', 'email' => 'held@machine.local', 'is_email_confirmed' => 1],
                ['id' => 6, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1, 'preferences' => json_encode(['notify_newPost_email' => false])],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Original', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1, 'last_post_number' => 1, 'last_post_id' => 1],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now()->subDay(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>foo bar</p></t>', 'number' => 1],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Trusted', 'name_plural' => 'Trusted'],
                ['id' => 11, 'name_singular' => 'Approver', 'name_plural' => 'Approvers'],
            ],
            'group_user' => [
                ['user_id' => self::REPLIER, 'group_id' => 10],
                ['user_id' => self::MODERATOR, 'group_id' => 11],
            ],
            'group_permission' => [
                ['group_id' => 10, 'permission' => 'discussion.replyWithoutApproval'],
                ['group_id' => 10, 'permission' => 'discussion.rename'],
                ['group_id' => 11, 'permission' => 'discussion.approvePosts'],
                ['group_id' => 11, 'permission' => 'discussion.hidePosts'],
                ['group_id' => Group::MEMBER_ID, 'permission' => 'postWithoutThrottle'],
            ],
            'discussion_user' => [
                ['discussion_id' => 1, 'user_id' => self::FOLLOWER, 'last_read_post_number' => 1, 'last_read_at' => Carbon::now()->subHour(), 'subscription' => 'follow'],
                ['discussion_id' => 1, 'user_id' => self::FOLLOWER_OF_EVERY_REPLY, 'last_read_post_number' => 1, 'last_read_at' => Carbon::now()->subHour(), 'subscription' => 'follow'],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function bootForum(): void
    {
        $this->app();

        $this->database()->table('group_permission')
            ->where('group_id', Group::MEMBER_ID)
            ->where('permission', 'discussion.replyWithoutApproval')
            ->delete();
    }

    private function reply(int $userId = self::REPLIER): Post
    {
        $response = $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => $userId,
            'json' => ['data' => [
                'type' => 'posts',
                'attributes' => ['content' => 'reply with predetermined content for automated testing - too-obscure'],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
            ]],
        ]));

        $body = $response->getBody()->getContents();
        $this->assertSame(201, $response->getStatusCode(), $body);

        return Post::query()->findOrFail(json_decode($body, true)['data']['id']);
    }

    private function updatePost(Post $post, array $attributes): void
    {
        $response = $this->send($this->request('PATCH', '/api/posts/'.$post->id, [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'posts', 'id' => (string) $post->id, 'attributes' => $attributes]],
        ]));

        $this->assertSame(200, $response->getStatusCode(), $response->getBody()->getContents());
    }

    private function updateDiscussion(array $attributes, int $userId = 1): void
    {
        $response = $this->send($this->request('PATCH', '/api/discussions/1', [
            'authenticatedAs' => $userId,
            'json' => ['data' => ['type' => 'discussions', 'id' => '1', 'attributes' => $attributes]],
        ]));

        $this->assertSame(200, $response->getStatusCode(), $response->getBody()->getContents());
    }

    private function readTo(int $number, int $userId = self::FOLLOWER): void
    {
        $this->updateDiscussion(['lastReadPostNumber' => $number], $userId);
    }

    private function moderatorFollows(): void
    {
        $this->database()->table('discussion_user')->insert(['discussion_id' => 1, 'user_id' => self::MODERATOR, 'last_read_post_number' => 1, 'last_read_at' => Carbon::now()->subHour(), 'subscription' => 'follow']);
    }

    /**
     * Reading and posting are only told apart to the second.
     */
    private function wait(): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(5));
    }

    private function createGap(string $gap): void
    {
        match ($gap) {
            // Renames by one user merge into one event post.
            'rename' => $this->updateDiscussion(['title' => 'Renamed '.++$this->renames], $this->renames % 2 ? 1 : self::REPLIER),
            'hidden reply' => $this->updatePost($this->reply(), ['isHidden' => true]),
            'held reply' => $this->reply(self::HELD_REPLIER),
        };
    }

    /**
     * @return int[] The numbers of the posts the user was alerted to.
     */
    private function alertedTo(int $userId = self::FOLLOWER): array
    {
        return Notification::query()
            ->where('user_id', $userId)
            ->where('type', 'newPost')
            ->where('is_deleted', false)
            ->orderBy('id')
            ->get()
            ->map(fn (Notification $notification): int => $notification->data['postNumber'])
            ->all();
    }

    /**
     * Hold reply notification jobs back, as a queue with a worker does.
     *
     * @return callable(): void Runs the jobs held so far.
     */
    private function holdReplyJobs(): callable
    {
        $container = $this->app()->getContainer();
        $held = [];

        $queue = m::mock(Queue::class);
        $queue->shouldReceive('push')->andReturnUsing(function (object $job) use (&$held, $container): void {
            if ($job instanceof SendReplyNotification) {
                $held[] = serialize($job);
            } else {
                $container->call([$job, 'handle']);
            }
        });
        $container->instance(Queue::class, $queue);

        return function () use (&$held, $container): void {
            foreach (array_splice($held, 0) as $job) {
                $container->call([unserialize($job), 'handle']);
            }
        };
    }

    public static function gaps(): array
    {
        return [
            'an event post' => ['rename'],
            'a hidden reply' => ['hidden reply'],
            'a reply held for approval' => ['held reply'],
        ];
    }

    #[Test]
    #[DataProvider('gaps')]
    public function a_caught_up_follower_is_alerted_to_the_next_visible_reply_only(string $gap): void
    {
        $this->bootForum();

        $this->createGap($gap);
        $this->createGap($gap);
        $this->assertSame([], $this->alertedTo());

        $next = $this->reply();
        $this->reply();

        $this->assertSame(4, $next->number);
        $this->assertSame([4], $this->alertedTo());
    }

    #[Test]
    #[DataProvider('gaps')]
    public function a_follower_with_an_unread_reply_before_the_gap_is_not_alerted_again(string $gap): void
    {
        $this->bootForum();

        $unread = $this->reply();
        $this->createGap($gap);
        $last = $this->reply();

        $this->assertSame([$unread->number], $this->alertedTo());
        $this->assertContains($last->number, $this->alertedTo(self::FOLLOWER_OF_EVERY_REPLY));
    }

    #[Test]
    public function a_reply_that_takes_the_number_of_a_removed_event_post_is_alerted(): void
    {
        $this->bootForum();

        $this->updateDiscussion(['title' => 'Renamed']);
        $this->readTo(2);
        $this->wait();
        $this->updateDiscussion(['title' => 'Original']);

        $this->assertSame(2, $this->reply()->number);
        $this->assertSame([2], $this->alertedTo());
    }

    #[Test]
    public function a_follower_who_never_opened_the_discussion_is_not_alerted(): void
    {
        $this->bootForum();
        $this->database()->table('discussion_user')->where('user_id', self::FOLLOWER)->update(['last_read_post_number' => null, 'last_read_at' => null]);

        $this->reply();

        $this->assertSame([], $this->alertedTo());
    }

    #[Test]
    public function approving_a_reply_behind_the_read_position_alerts_a_caught_up_follower(): void
    {
        $this->bootForum();

        $held = $this->reply(self::HELD_REPLIER);
        $later = $this->reply();
        $this->readTo($later->number);
        $this->wait();

        $this->updatePost($held, ['isApproved' => true]);

        $this->assertSame([$later->number, $held->number], $this->alertedTo());
    }

    #[Test]
    public function approving_a_reply_does_not_alert_a_follower_with_a_later_reply_unread(): void
    {
        $this->bootForum();

        $held = $this->reply(self::HELD_REPLIER);
        $later = $this->reply();

        $this->updatePost($held, ['isApproved' => true]);

        $this->assertSame([$later->number], $this->alertedTo());
        $this->assertSame([$later->number, $held->number], $this->alertedTo(self::FOLLOWER_OF_EVERY_REPLY));
    }

    #[Test]
    public function approving_a_reply_alerts_a_follower_who_read_an_event_post_after_it(): void
    {
        $this->bootForum();

        $held = $this->reply(self::HELD_REPLIER);
        $this->updateDiscussion(['title' => 'Renamed']);
        $this->readTo(3);
        $this->wait();

        $this->updatePost($held, ['isApproved' => true]);

        $this->assertSame([$held->number], $this->alertedTo());
    }

    #[Test]
    public function a_held_reply_does_not_alert_a_caught_up_moderator_who_can_see_it(): void
    {
        $this->bootForum();
        $this->moderatorFollows();

        $this->reply(self::HELD_REPLIER);
        $this->assertSame([], $this->alertedTo(self::MODERATOR));

        $next = $this->reply();
        $this->assertSame([$next->number], $this->alertedTo(self::MODERATOR));
    }

    #[Test]
    public function a_reply_hidden_as_it_was_posted_does_not_alert_a_moderator_who_can_see_it(): void
    {
        // As Akismet does with spam.
        $this->extend((new Extend\Event())->listen(Saving::class, function (Saving $event): void {
            if (! $event->post->exists && $event->post instanceof CommentPost) {
                $event->post->hide();
            }
        }));
        $this->bootForum();
        $this->moderatorFollows();

        $this->reply();

        $this->assertSame([], $this->alertedTo(self::MODERATOR));
    }

    #[Test]
    public function approving_a_reply_does_not_alert_a_moderator_who_read_it_while_held(): void
    {
        $this->bootForum();
        $this->moderatorFollows();

        $held = $this->reply(self::HELD_REPLIER);
        $this->readTo($held->number, self::MODERATOR);
        $this->wait();
        $this->updatePost($held, ['isApproved' => true]);

        $this->assertSame([], $this->alertedTo(self::MODERATOR));
        $this->assertSame([$held->number], $this->alertedTo());
    }

    #[Test]
    public function approving_a_reply_alerts_a_moderator_who_has_not_read_it(): void
    {
        $this->bootForum();
        $this->moderatorFollows();

        $held = $this->reply(self::HELD_REPLIER);
        $this->updatePost($held, ['isApproved' => true]);

        $this->assertSame([$held->number], $this->alertedTo(self::MODERATOR));
    }

    #[Test]
    public function approving_a_reply_held_again_after_an_edit_does_not_alert_those_who_read_past_it(): void
    {
        $this->bootForum();

        $this->reply();
        $this->readTo(2);
        $this->wait();

        // As Akismet does when an edit looks like spam.
        $edited = Post::query()->findOrFail(1);
        $edited->edited_at = Carbon::now();
        $edited->is_approved = false;
        $edited->save();
        $this->updatePost($edited, ['isApproved' => true]);

        $this->assertSame([2], $this->alertedTo());
    }

    #[Test]
    public function a_reply_hidden_before_the_job_ran_does_not_alert_a_moderator_who_can_see_it(): void
    {
        $this->bootForum();
        $this->moderatorFollows();
        $runJobs = $this->holdReplyJobs();

        $this->updatePost($this->reply(), ['isHidden' => true]);
        $runJobs();

        $this->assertSame([], $this->alertedTo(self::MODERATOR));
    }

    #[Test]
    public function the_job_from_when_a_held_reply_was_posted_keeps_the_alert_of_its_approval(): void
    {
        $this->bootForum();

        $runPostedJob = $this->holdReplyJobs();
        $held = $this->reply(self::HELD_REPLIER);
        $runApprovalJob = $this->holdReplyJobs();
        $this->updatePost($held, ['isApproved' => true]);

        $runApprovalJob();
        $runPostedJob();

        $this->assertSame([$held->number], $this->alertedTo());
    }

    #[Test]
    #[DataProvider('simultaneousOrders')]
    public function replies_posted_at_the_same_moment_alert_to_the_first(array $order): void
    {
        $this->bootForum();

        // Both are stored, and counted in the discussion, before either's event is dispatched.
        $posts = [];
        foreach ([2, 3] as $number) {
            $post = new CommentPost();
            $post->discussion_id = 1;
            $post->user_id = self::REPLIER;
            $post->created_at = Carbon::now();
            $post->setParsedContentAttribute('<t><p>simultaneous</p></t>');
            $post->save();
            $this->assertSame($number, $post->number);
            $posts[$number] = $post;
        }
        Discussion::query()->findOrFail(1)->refreshLastPost()->save();

        foreach ($order as $number) {
            $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new Posted(Post::query()->findOrFail($posts[$number]->id)));
        }

        $this->assertSame([2], $this->alertedTo());
    }

    public static function simultaneousOrders(): array
    {
        return [[[2, 3]], [[3, 2]]];
    }

    #[Test]
    public function a_reply_is_alerted_when_more_were_posted_before_the_job_ran(): void
    {
        $this->bootForum();
        $runJobs = $this->holdReplyJobs();

        $this->updateDiscussion(['title' => 'Renamed']);
        $first = $this->reply();
        $this->reply();
        $runJobs();

        $this->assertSame([$first->number], $this->alertedTo());
    }

    #[Test]
    public function a_reply_is_alerted_when_an_earlier_one_was_approved_before_the_job_ran(): void
    {
        $this->bootForum();
        $runJobs = $this->holdReplyJobs();

        // The held reply's own job from when it was posted is among these.
        $held = $this->reply(self::HELD_REPLIER);
        $later = $this->reply();
        $this->updatePost($held, ['isApproved' => true]);
        $runJobs();

        $this->assertSame([$later->number], $this->alertedTo());
    }

    #[Test]
    public function a_reply_is_alerted_when_the_one_before_it_was_hidden_before_the_job_ran(): void
    {
        $this->bootForum();
        $runJobs = $this->holdReplyJobs();

        $before = $this->reply();
        $runJobs();
        $later = $this->reply();
        $this->updatePost($before, ['isHidden' => true]);
        $runJobs();

        $this->assertSame([$later->number], $this->alertedTo());
    }

    #[Test]
    public function a_reply_read_before_the_job_ran_is_not_alerted(): void
    {
        $this->bootForum();
        $runJobs = $this->holdReplyJobs();

        $reply = $this->reply();
        $this->readTo($reply->number);
        $runJobs();

        $this->assertSame([], $this->alertedTo());
    }

    #[Test]
    public function a_job_queued_before_the_update_still_runs(): void
    {
        $this->bootForum();

        // What 2.1.2 queued: the post, and the discussion's last post number with the post counted in.
        $this->holdReplyJobs();
        $this->updateDiscussion(['title' => 'Renamed']);
        $reply = $this->reply();

        $class = new ReflectionClass(SendReplyNotification::class);
        $job = $class->newInstanceWithoutConstructor();
        $class->getProperty('post')->setValue($job, $reply);
        $class->getProperty('lastPostNumber')->setValue($job, $reply->number);

        $this->app()->getContainer()->call([unserialize(serialize($job)), 'handle']);

        $this->assertSame([$reply->number], $this->alertedTo());
    }
}
