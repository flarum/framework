<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Likes\Event\PostWasLiked;
use Flarum\Post\Event\Posted;
use Flarum\Post\Post;
use Flarum\Realtime\Extend\Realtime;
use Flarum\Realtime\Push\Jobs\SendGeneratedPayloadJob;
use Flarum\Realtime\Push\Jobs\SendTriggerJob;
use Flarum\Realtime\Push\Payload\Generator;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\NullQueue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Pusher\Pusher;

/**
 * A post reaches connected members only when they can see its discussion. Post
 * events never go to the public channel (see #5174).
 */
class SendTriggerJobTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-realtime');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(), // id 2
                ['id' => 3, 'username' => 'other', 'email' => 'other@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Public', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 2],
                // Hidden: only admin can see it.
                ['id' => 2, 'title' => 'Hidden', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 3, 'comment_count' => 2, 'hidden_at' => Carbon::now()],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>First</p></t>'],
                ['id' => 2, 'number' => 2, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Reply</p></t>'],
                ['id' => 3, 'number' => 1, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>First</p></t>'],
                ['id' => 4, 'number' => 2, 'discussion_id' => 2, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Reply</p></t>'],
            ],
        ]);
    }

    #[Test]
    public function a_reply_in_a_public_discussion_is_pushed_to_connected_members(): void
    {
        $recipients = $this->trigger(postId: 2, connected: [1, 2, 3], actorId: 1);

        $this->assertSame(['1', '2', '3'], $recipients);
    }

    #[Test]
    public function only_the_tab_that_made_the_change_is_left_out(): void
    {
        $params = [];
        $this->deliver(postId: 2, connected: [1, 2, 3], actorId: 1, originSocket: '123.456', params: $params);

        $this->assertSame([
            'private-user=1' => ['socket_id' => '123.456'],
            'private-user=2' => [],
            'private-user=3' => [],
        ], $params);
    }

    #[Test]
    public function without_an_origin_socket_every_session_of_the_actor_is_sent_it(): void
    {
        $params = [];
        $this->deliver(postId: 2, connected: [1, 2], actorId: 1, params: $params);

        $this->assertSame(['private-user=1' => [], 'private-user=2' => []], $params);
    }

    /**
     * Building the actor's payload costs internal API requests: not worth it
     * when the server would only leave it out again.
     */
    #[Test]
    public function an_actor_whose_only_connection_made_the_change_is_not_sent_it(): void
    {
        $recipients = $this->trigger(postId: 2, connected: [1, 2], actorId: 1, originSocket: '123.456', sockets: [1 => ['123.456'], 2 => ['9.9']]);

        $this->assertSame(['2'], $recipients);
    }

    #[Test]
    public function an_actor_with_another_connection_is_sent_it(): void
    {
        $recipients = $this->trigger(postId: 2, connected: [1, 2], actorId: 1, originSocket: '123.456', sockets: [1 => ['123.456', '7.7'], 2 => ['9.9']]);

        $this->assertSame(['1', '2'], $recipients);
    }

    /**
     * Posted from the phone, whose tab closed before the job ran: the one
     * connection left is the desktop's.
     */
    #[Test]
    public function an_actor_whose_one_connection_is_another_tab_is_sent_it(): void
    {
        $recipients = $this->trigger(postId: 2, connected: [1, 2], actorId: 1, originSocket: '123.456', sockets: [1 => ['7.7'], 2 => ['9.9']]);

        $this->assertSame(['1', '2'], $recipients);
    }

    #[Test]
    public function a_reply_in_a_hidden_discussion_only_goes_to_members_who_can_see_it(): void
    {
        $recipients = $this->trigger(postId: 4, connected: [1, 2, 3], actorId: null);

        $this->assertSame(['1'], $recipients);
    }

    /**
     * A reply awaiting approval in a public discussion: what is actually sent
     * is decided per recipient, and only the admin, who can approve it, and
     * its author can see the post.
     */
    #[Test]
    public function a_reply_awaiting_approval_reaches_nobody_who_cannot_approve_it(): void
    {
        $this->extension('flarum-realtime', 'flarum-approval');

        // As approval saves a held reply: unapproved, and private until it is
        // approved.
        $this->prepareDatabase([
            Post::class => [
                ['id' => 5, 'number' => 3, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>Pending</p></t>', 'is_approved' => 0, 'is_private' => 1],
            ],
        ]);

        $this->assertSame(['private-user=1', 'private-user=3'], $this->deliver(postId: 5, connected: [1, 2, 3], actorId: 3));
    }

    /**
     * A reply in a discussion under a restricted tag: connected members only
     * receive it if they can see the discussion.
     */
    #[Test]
    public function a_reply_in_a_restricted_tag_reaches_nobody_who_cannot_see_the_tag(): void
    {
        $this->extension('flarum-realtime', 'flarum-tags');

        $this->prepareDatabase([
            Tag::class => [
                ['id' => 1, 'name' => 'Staff', 'slug' => 'staff', 'position' => 0, 'is_restricted' => 1],
            ],
            Discussion::class => [
                ['id' => 3, 'title' => 'Staff only', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 6, 'comment_count' => 2],
            ],
            'discussion_tag' => [
                ['discussion_id' => 3, 'tag_id' => 1],
            ],
            Post::class => [
                ['id' => 6, 'number' => 1, 'discussion_id' => 3, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>First</p></t>'],
                ['id' => 7, 'number' => 2, 'discussion_id' => 3, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Reply</p></t>'],
            ],
        ]);

        $this->assertSame(['1'], $this->trigger(postId: 7, connected: [1, 2, 3], actorId: null));
        $this->assertSame(['private-user=1'], $this->deliver(postId: 7, connected: [1, 2, 3], actorId: null));
    }

    /**
     * The sync queue serialises a job and restores it as a worker does, and a
     * guest has no row to be restored from.
     */
    #[Test]
    #[DataProvider('eventsCausedByAGuest')]
    public function what_a_guest_does_is_broadcast(string $event): void
    {
        $this->extend((new Realtime())->broadcastModelEvent(
            PostWasLiked::class,
            fn (PostWasLiked $event) => $event->post,
            fn (PostWasLiked $event) => $event->user,
        ));

        $sent = [];
        $this->app()->getContainer()->instance(Pusher::class, $this->pusher([1, 2], $sent));

        $this->app()->getContainer()->make(Dispatcher::class)->dispatch(new $event(Post::query()->findOrFail(2), new Guest()));

        $this->assertContains('private-user=1', $sent);
        $this->assertContains('private-user=2', $sent);
    }

    public static function eventsCausedByAGuest(): array
    {
        return [
            'listened to by realtime' => [Posted::class],
            'registered by an extension' => [PostWasLiked::class],
        ];
    }

    /**
     * Run the job for a post, then run every payload job it queued, and
     * return the channels something was actually sent on.
     *
     * @param int[] $connected
     * @param array<string, array> $params the trigger parameters per channel, filled in
     * @return string[]
     */
    private function deliver(int $postId, array $connected, ?int $actorId, ?string $originSocket = null, array &$params = []): array
    {
        $sent = [];
        $pusher = $this->pusher($connected, $sent, $params);
        $this->app()->getContainer()->instance(Pusher::class, $pusher);

        $post = Post::query()->findOrFail($postId);
        $actor = $actorId ? User::query()->findOrFail($actorId) : null;

        $pushed = [];
        (new SendTriggerJob(Posted::class, $post, $actor, $originSocket))($this->recordingQueue($pushed));

        $generator = $this->app()->getContainer()->make(Generator::class);

        foreach ($pushed as $job) {
            $job->handle($generator, $pusher);
        }

        sort($sent);
        ksort($params);

        return $sent;
    }

    /**
     * Run the job for a post and return who each queued payload is for: a
     * user id, or `public`.
     *
     * @param int[] $connected
     * @return string[]
     */
    private function trigger(int $postId, array $connected, ?int $actorId, ?string $originSocket = null, array $sockets = []): array
    {
        $sent = $params = [];
        $this->app()->getContainer()->instance(Pusher::class, $this->pusher($connected, $sent, $params, $sockets));

        $post = Post::query()->findOrFail($postId);
        $actor = $actorId ? User::query()->findOrFail($actorId) : null;

        $pushed = [];
        (new SendTriggerJob(Posted::class, $post, $actor, $originSocket))($this->recordingQueue($pushed));

        $recipients = [];

        foreach ($pushed as $job) {
            $this->assertInstanceOf(SendGeneratedPayloadJob::class, $job);

            /** @var User|null $recipient */
            $recipient = (new \ReflectionProperty($job, 'recipient'))->getValue($job);
            $recipients[] = $recipient ? (string) $recipient->id : 'public';
        }

        sort($recipients);

        return $recipients;
    }

    /**
     * @param int[] $connected
     * @param string[] $sent channels triggered, filled in as it happens
     * @param array<string, array> $params trigger parameters per channel
     * @param array<int, string[]> $sockets each user's connections, as the server reports them
     */
    private function pusher(array $connected, array &$sent = [], array &$params = [], array $sockets = []): Pusher
    {
        return new class($connected, $sent, $params, $sockets) extends Pusher {
            /**
             * @param int[] $connected
             * @param string[] $sent
             * @param array<string, array> $params
             * @param array<int, string[]> $sockets
             */
            public function __construct(private readonly array $connected, private array &$sent, private array &$params, private readonly array $sockets)
            {
                parent::__construct('key', 'secret', 'app');
            }

            public function trigger($channels, string $event, $data, array $params = [], bool $already_encoded = false): object
            {
                foreach ((array) $channels as $channel) {
                    $this->sent[] = $channel;
                    $this->params[$channel] = $params;
                }

                return (object) [];
            }

            public function getChannels(array $params = []): object
            {
                $channels = [];

                $info = explode(',', $params['info'] ?? '');

                foreach ($this->connected as $id) {
                    $name = "private-user=$id";

                    if (! str_starts_with($name, $params['filter_by_prefix'] ?? '')) {
                        continue;
                    }

                    $channels[$name] = new \stdClass;

                    if (isset($this->sockets[$id]) && in_array('subscription_count', $info)) {
                        $channels[$name]->subscription_count = count($this->sockets[$id]);
                    }

                    if (isset($this->sockets[$id]) && in_array('socket_ids', $info)) {
                        $channels[$name]->socket_ids = $this->sockets[$id];
                    }
                }

                return (object) ['channels' => (object) $channels];
            }
        };
    }

    /**
     * @param array<int, object> $pushed
     */
    private function recordingQueue(array &$pushed): NullQueue
    {
        return new class($pushed) extends NullQueue {
            /** @param array<int, object> $pushed */
            public function __construct(private array &$pushed)
            {
            }

            public function push($job, $data = '', $queue = null)
            {
                $this->pushed[] = $job;

                return null;
            }
        };
    }
}
