<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Subscriptions\Tests\integration\api\discussions;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ReadNewPostNotificationsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-subscriptions');

        $post = fn (int $id, int $number): array => [
            'id' => $id, 'number' => $number, 'discussion_id' => 1, 'created_at' => Carbon::now()->subDay(),
            'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>Text</p></t>',
        ];
        $notification = fn (int $id, int $number): array => [
            'id' => $id, 'user_id' => 2, 'from_user_id' => 1, 'type' => 'newPost', 'subject_id' => 1,
            'data' => json_encode(['postNumber' => $number]), 'created_at' => Carbon::now()->subHour(), 'is_deleted' => 0,
        ];

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Discussion::class => [
                ['id' => 1, 'title' => 'One', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 4, 'last_post_number' => 10],
            ],
            Post::class => [$post(1, 1), $post(2, 8), $post(3, 9), $post(4, 10)],
            Notification::class => [$notification(1, 8), $notification(2, 9), $notification(3, 10)],
        ]);
    }

    #[Test]
    public function reading_new_posts_reads_the_notifications_about_them(): void
    {
        $response = $this->send($this->request('PATCH', '/api/discussions/1', [
            'authenticatedAs' => 2,
            'json' => ['data' => ['type' => 'discussions', 'id' => '1', 'attributes' => ['lastReadPostNumber' => 9]]],
        ]));

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([3], Notification::query()->whereNull('read_at')->pluck('id')->all());
    }
}
