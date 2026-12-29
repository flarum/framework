<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ReadMentionNotificationsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-mentions');

        $post = fn (int $id, int $discussion, int $number, int $user = 1): array => [
            'id' => $id, 'number' => $number, 'discussion_id' => $discussion, 'created_at' => Carbon::now()->subDay(),
            'user_id' => $user, 'type' => 'comment', 'content' => '<t><p>Text</p></t>',
        ];
        $notification = fn (int $id, string $type, int $subject, ?array $data = null): array => [
            'id' => $id, 'user_id' => 2, 'from_user_id' => 1, 'type' => $type, 'subject_id' => $subject,
            'data' => $data === null ? null : json_encode($data), 'created_at' => Carbon::now()->subHour(), 'is_deleted' => 0,
        ];

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Discussion::class => [
                ['id' => 1, 'title' => 'One', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 3, 'last_post_number' => 10],
                ['id' => 2, 'title' => 'Two', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 4, 'comment_count' => 2, 'last_post_number' => 9],
            ],
            // The user's own posts are 2 and 4.
            Post::class => [$post(1, 1, 1), $post(2, 1, 2, 2), $post(3, 1, 9), $post(6, 1, 10), $post(4, 2, 1, 2), $post(5, 2, 9)],
            Notification::class => [
                $notification(1, 'userMentioned', 3),
                $notification(2, 'userMentioned', 6),
                $notification(3, 'groupMentioned', 3),
                $notification(4, 'groupMentioned', 6),
                // Replies to post 2 from the same discussion.
                $notification(5, 'postMentioned', 2, ['replyNumber' => 9, 'discussionId' => 1]),
                $notification(6, 'postMentioned', 2, ['replyNumber' => 10, 'discussionId' => 1]),
                // A reply in discussion 1 to a post in discussion 2.
                $notification(7, 'postMentioned', 4, ['replyNumber' => 9, 'discussionId' => 1]),
                // A reply in discussion 2.
                $notification(8, 'postMentioned', 4, ['replyNumber' => 9, 'discussionId' => 2]),
            ],
        ]);
    }

    /** @return int[] */
    private function unreadAfterReading(int $discussionId, int $number): array
    {
        $response = $this->send($this->request('PATCH', "/api/discussions/$discussionId", [
            'authenticatedAs' => 2,
            'json' => ['data' => ['type' => 'discussions', 'id' => (string) $discussionId, 'attributes' => ['lastReadPostNumber' => $number]]],
        ]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return Notification::query()->whereNull('read_at')->orderBy('id')->pluck('id')->all();
    }

    #[Test]
    public function reading_the_post_with_the_mention_reads_the_notification(): void
    {
        $this->assertSame([2, 4, 6, 8], $this->unreadAfterReading(1, 9));
    }

    #[Test]
    public function reading_ones_own_mentioned_post_does_not(): void
    {
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8], $this->unreadAfterReading(1, 2));
    }

    #[Test]
    public function a_reply_notification_without_a_discussion_is_about_one_in_the_mentioned_posts_discussion(): void
    {
        $this->app();
        Notification::query()->whereKey(5)->update(['data' => json_encode(['replyNumber' => 9])]);
        Notification::query()->whereKey(8)->update(['data' => json_encode(['replyNumber' => 9])]);

        $this->assertSame([2, 4, 6, 8], $this->unreadAfterReading(1, 9));
    }
}
