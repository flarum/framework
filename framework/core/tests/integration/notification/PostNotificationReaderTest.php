<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\notification;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\AboutPostInterface;
use Flarum\Notification\Blueprint\AboutSubjectPost;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Job\SendNotificationsJob;
use Flarum\Notification\Notification;
use Flarum\Notification\NotificationScope;
use Flarum\Notification\PostNotificationReader;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class PostNotificationReaderTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extend((new Extend\Notification())
            ->type(AboutPostBlueprint::class, ['alert'])
            ->type(NotAboutPostBlueprint::class, ['alert']));

        $post = fn (int $id, int $discussion, int $number): array => [
            'id' => $id, 'number' => $number, 'discussion_id' => $discussion, 'created_at' => Carbon::now()->subDay(),
            'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Text</p></t>',
        ];
        $notification = fn (int $id, string $type, int $subject, int $user = 2): array => [
            'id' => $id, 'user_id' => $user, 'from_user_id' => 1, 'type' => $type, 'subject_id' => $subject,
            'created_at' => Carbon::now()->subHour(), 'is_deleted' => 0,
        ];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'other', 'email' => 'other@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'One', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 3, 'last_post_number' => 3],
                ['id' => 2, 'title' => 'Two', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 4, 'comment_count' => 1, 'last_post_number' => 1],
            ],
            Post::class => [$post(1, 1, 1), $post(2, 1, 2), $post(3, 1, 3), $post(4, 2, 1)],
            Notification::class => [
                $notification(1, 'aboutPost', 2),
                $notification(2, 'aboutPost', 3),
                $notification(3, 'aboutPost', 4),
                $notification(4, 'notAboutPost', 2),
                $notification(5, 'aboutPost', 2, 3),
            ],
        ]);
    }

    /** @return int[] */
    private function unread(): array
    {
        return Notification::query()->whereNull('read_at')->orderBy('id')->pluck('id')->all();
    }

    private function readUpTo(int $number): array
    {
        $response = $this->send($this->request('PATCH', '/api/discussions/1', [
            'authenticatedAs' => 2,
            'json' => ['data' => ['type' => 'discussions', 'id' => '1', 'attributes' => ['lastReadPostNumber' => $number]]],
        ]));

        $this->assertSame(200, $response->getStatusCode(), $body = (string) $response->getBody());

        return json_decode($body, true);
    }

    #[Test]
    public function reading_posts_reads_the_notifications_about_them(): void
    {
        $body = $this->readUpTo(2);

        $this->assertSame([2, 3, 4, 5], $this->unread());
        $this->assertSame(['unreadNotificationCount' => 3, 'newNotificationCount' => 3], $body['meta']);
    }

    #[Test]
    public function the_counts_are_only_sent_to_someone_marking_as_read(): void
    {
        $response = $this->send($this->request('PATCH', '/api/discussions/1', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'discussions', 'id' => '1', 'attributes' => ['title' => 'Renamed']]],
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('meta', json_decode((string) $response->getBody(), true));
    }

    #[Test]
    public function a_notification_left_over_from_a_post_already_read_is_read_when_the_position_is_saved_again(): void
    {
        $this->database()->table('discussion_user')->insert(['user_id' => 2, 'discussion_id' => 1, 'last_read_post_number' => 3, 'last_read_at' => Carbon::now()]);

        $this->readUpTo(3);

        $this->assertSame([3, 4, 5], $this->unread());
    }

    private function showsUnreadPostNotifications(): bool
    {
        $response = $this->send($this->request('GET', '/api/discussions/1', ['authenticatedAs' => 2]));

        return json_decode((string) $response->getBody(), true)['meta']['hasUnreadPostNotifications'];
    }

    #[Test]
    public function a_discussion_tells_whether_a_notification_about_a_post_already_read_is_unread(): void
    {
        $this->database()->table('discussion_user')->insert(['user_id' => 2, 'discussion_id' => 1, 'last_read_post_number' => 1, 'last_read_at' => Carbon::now()]);

        $this->assertFalse($this->showsUnreadPostNotifications(), 'the unread ones are about later posts');

        $this->database()->table('discussion_user')->update(['last_read_post_number' => 3]);
        $this->assertTrue($this->showsUnreadPostNotifications());

        $this->readUpTo(3);
        $this->assertFalse($this->showsUnreadPostNotifications());
    }

    #[Test]
    public function a_notification_that_came_after_its_post_was_read_stays_unread_when_reading_on(): void
    {
        $this->database()->table('discussion_user')->insert(['user_id' => 2, 'discussion_id' => 1, 'last_read_post_number' => 2, 'last_read_at' => Carbon::now()->subHours(2)]);

        $this->assertFalse($this->showsUnreadPostNotifications());

        $this->readUpTo(3);

        $this->assertSame([1, 3, 4, 5], $this->unread());
    }

    #[Test]
    public function a_notification_about_a_post_hidden_while_it_waited_arrives_unread(): void
    {
        $this->app();
        Post::query()->whereKey(2)->update(['hidden_at' => Carbon::now()]);

        $this->assertNull($this->notifyAbout(2, Carbon::now()->addMinute())->read_at);
    }

    #[Test]
    public function a_notification_sent_outside_a_scope_goes_by_when_it_was_queued(): void
    {
        $this->app();
        Notification::query()->delete();
        $this->database()->table('discussion_user')->insert(['user_id' => 2, 'discussion_id' => 1, 'last_read_post_number' => 2, 'last_read_at' => Carbon::now()->addMinute()]);

        $job = unserialize(serialize(new SendNotificationsJob(new AboutPostBlueprint(Post::find(2)), [User::find(2)])));
        $job->handle();

        $this->assertNotNull(Notification::query()->sole()->read_at);
    }

    #[Test]
    public function a_notification_about_a_post_the_user_cannot_see_stays_unread(): void
    {
        $this->app();
        Post::query()->whereKey(2)->update(['hidden_at' => Carbon::now()]);

        $body = $this->readUpTo(3);

        $this->assertSame([1, 3, 4, 5], $this->unread());
        $this->assertSame(1, $body['meta']['unreadNotificationCount']);
    }

    #[Test]
    public function replying_answers_with_the_counts_too(): void
    {
        $response = $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => 2,
            'json' => ['data' => [
                'type' => 'posts',
                'attributes' => ['content' => 'A reply'],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
            ]],
        ]));

        $this->assertSame(201, $response->getStatusCode(), $body = (string) $response->getBody());
        $this->assertSame([3, 4, 5], $this->unread());
        $this->assertSame(['unreadNotificationCount' => 2, 'newNotificationCount' => 2], json_decode($body, true)['meta']);
    }

    #[Test]
    public function marking_all_discussions_as_read_reads_every_notification_about_a_post(): void
    {
        $response = $this->send($this->request('POST', '/api/discussions/read', ['authenticatedAs' => 2]));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame([4, 5], $this->unread());
    }

    #[Test]
    public function marking_all_discussions_as_read_through_the_user_does_too(): void
    {
        $response = $this->send($this->request('PATCH', '/api/users/2', [
            'authenticatedAs' => 2,
            'json' => ['data' => ['type' => 'users', 'id' => '2', 'attributes' => ['markedAllAsReadAt' => Carbon::now()->toAtomString()]]],
        ]));

        $this->assertSame(1, json_decode((string) $response->getBody(), true)['data']['attributes']['unreadNotificationCount']);
        $this->assertSame([4, 5], $this->unread());
    }

    #[Test]
    public function marking_a_filtered_list_as_read_reads_only_the_notifications_about_its_discussions(): void
    {
        $this->app();
        Discussion::query()->whereKey(1)->update(['user_id' => 3]);

        $response = $this->send($this->request('POST', '/api/discussions/read', ['authenticatedAs' => 2])
            ->withQueryParams(['filter' => ['author' => 'other']]));

        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([3, 4, 5], $this->unread());
    }

    #[Test]
    public function marking_all_discussions_as_read_leaves_a_notification_that_came_after(): void
    {
        $this->app();
        User::query()->whereKey(2)->update(['marked_all_as_read_at' => Carbon::now()]);
        Notification::query()->whereKey(1)->update(['created_at' => Carbon::now()->addMinute()]);

        $this->app()->getContainer()->make(PostNotificationReader::class)->readAll(User::find(2));

        $this->assertSame([1, 4, 5], $this->unread());
    }

    /** Runs the job for a notification caused now, about a post read at the given time. */
    private function notifyAbout(int $postId, Carbon $readAt): Notification
    {
        $this->app();
        Notification::query()->delete();
        $this->database()->table('discussion_user')->insert(['user_id' => 2, 'discussion_id' => 1, 'last_read_post_number' => 2, 'last_read_at' => $readAt]);

        return $this->runJobAbout($postId);
    }

    private function runJobAbout(int $postId): Notification
    {
        NotificationScope::run(fn () => (new SendNotificationsJob(new AboutPostBlueprint(Post::find($postId)), [User::find(2)]))->handle());

        return Notification::query()->sole();
    }

    #[Test]
    public function a_notification_that_waited_while_everything_was_marked_as_read_arrives_read(): void
    {
        $this->app();
        Notification::query()->delete();

        User::query()->whereKey(2)->update(['marked_all_as_read_at' => Carbon::now()->subMinute()]);
        $this->assertNull($this->runJobAbout(2)->read_at);

        Notification::query()->delete();
        User::query()->whereKey(2)->update(['marked_all_as_read_at' => Carbon::now()->addMinute()]);
        $this->assertNotNull($this->runJobAbout(2)->read_at);
    }

    #[Test]
    public function a_retried_job_reads_a_notification_it_only_got_to_insert(): void
    {
        $this->app();
        Notification::query()->delete();
        Notification::notify([User::find(2)], new AboutPostBlueprint(Post::find(2)));
        $this->database()->table('discussion_user')->insert(['user_id' => 2, 'discussion_id' => 1, 'last_read_post_number' => 2, 'last_read_at' => Carbon::now()->addMinute()]);

        $this->assertNotNull($this->runJobAbout(2)->read_at);
    }

    #[Test]
    public function reading_a_post_in_the_same_second_as_the_action_counts_only_if_the_post_is_new(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());

        try {
            $this->assertNull($this->notifyAbout(2, Carbon::now())->read_at, 'read before a mention was edited in');

            Notification::query()->delete();
            Post::query()->whereKey(2)->update(['created_at' => Carbon::now()]);
            $this->assertNotNull($this->runJobAbout(2)->read_at, 'read as soon as it was posted');
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function a_notification_that_waited_in_the_queue_while_its_post_was_read_arrives_read(): void
    {
        $this->assertNotNull($this->notifyAbout(2, Carbon::now()->addMinute())->read_at);
    }

    #[Test]
    public function a_notification_about_a_change_to_a_post_read_before_arrives_unread(): void
    {
        $this->assertNull($this->notifyAbout(2, Carbon::now()->subMinute())->read_at);
    }

    #[Test]
    public function a_notification_about_a_post_not_read_yet_arrives_unread(): void
    {
        $this->assertNull($this->notifyAbout(3, Carbon::now()->addMinute())->read_at);
    }
}

class NotAboutPostBlueprint implements BlueprintInterface, AlertableInterface
{
    public function __construct(public Post $post)
    {
    }

    public function getFromUser(): ?User
    {
        return $this->post->user;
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
        return 'notAboutPost';
    }

    public static function getSubjectModel(): string
    {
        return Post::class;
    }
}

class AboutPostBlueprint extends NotAboutPostBlueprint implements AboutPostInterface
{
    use AboutSubjectPost;

    public static function getType(): string
    {
        return 'aboutPost';
    }
}
