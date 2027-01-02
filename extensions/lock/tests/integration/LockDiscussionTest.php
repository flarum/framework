<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Lock\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Lock\Post\DiscussionLockedPost;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class LockDiscussionTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-lock');

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            Discussion::class => [
                ['id' => 1, 'title' => 'Unlocked', 'user_id' => 2, 'created_at' => Carbon::now(), 'is_locked' => false],
                ['id' => 2, 'title' => 'Locked', 'user_id' => 2, 'created_at' => Carbon::now(), 'is_locked' => true],
                ['id' => 3, 'title' => 'Unlocked, author deleted', 'user_id' => null, 'created_at' => Carbon::now(), 'is_locked' => false],
                ['id' => 4, 'title' => 'Locked, author deleted', 'user_id' => null, 'created_at' => Carbon::now(), 'is_locked' => true],
            ],
        ]);
    }

    /**
     * @return array<string, array{int, bool, int[]}>
     */
    public static function discussions(): array
    {
        return [
            'locking notifies the author' => [1, true, [2]],
            'unlocking notifies the author' => [2, false, [2]],
            'locking without an author notifies no one' => [3, true, []],
            'unlocking without an author notifies no one' => [4, false, []],
        ];
    }

    /**
     * @param int[] $notified
     */
    #[Test]
    #[DataProvider('discussions')]
    public function changing_the_lock_adds_an_event_post_and_notifies_the_author(int $id, bool $lock, array $notified)
    {
        $response = $this->send(
            $this->request('PATCH', "/api/discussions/$id", [
                'authenticatedAs' => 1,
                'json' => ['data' => ['attributes' => ['isLocked' => $lock]]],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame($lock, Discussion::query()->findOrFail($id)->is_locked);

        $posts = Post::query()->where('discussion_id', $id)->where('type', DiscussionLockedPost::$type)->get();

        $this->assertCount(1, $posts);
        $this->assertSame(['locked' => $lock], $posts->first()->content);
        $this->assertEquals($notified, Notification::query()->where('type', 'discussionLocked')->pluck('user_id')->all());
    }

    /**
     * @return array<string, array{array<string, bool>, bool, list<array{locked: bool}>}>
     */
    public static function newDiscussions(): array
    {
        return [
            'not mentioning the lock' => [[], false, []],
            'unlocked' => [['isLocked' => false], false, []],
            'locked' => [['isLocked' => true], true, [['locked' => true]]],
        ];
    }

    /**
     * @param array<string, bool> $attributes
     * @param list<array{locked: bool}> $eventPosts
     */
    #[Test]
    #[DataProvider('newDiscussions')]
    public function creating_a_discussion_adds_an_event_post_only_when_it_starts_locked(array $attributes, bool $locked, array $eventPosts)
    {
        $response = $this->send(
            $this->request('POST', '/api/discussions', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['type' => 'discussions', 'attributes' => ['title' => 'A new discussion', 'content' => 'Hello'] + $attributes]],
            ])
        );

        $body = (string) $response->getBody();

        $this->assertEquals(201, $response->getStatusCode(), $body);

        $data = json_decode($body, true)['data'];

        $this->assertSame($locked, $data['attributes']['isLocked']);
        $this->assertSame($locked, Discussion::query()->findOrFail($data['id'])->is_locked);
        $this->assertSame($eventPosts, Post::query()->where('discussion_id', $data['id'])->where('type', DiscussionLockedPost::$type)->get()->pluck('content')->all());
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function unrelatedMembers(): array
    {
        return [
            'nothing else in the body' => [[]],
            'a dotted key naming an unlocked discussion' => [['data.relationships.discussion.data.id' => '1']],
        ];
    }

    /**
     * @param array<string, string> $members
     */
    #[Test]
    #[DataProvider('unrelatedMembers')]
    public function a_member_cannot_reply_to_a_locked_discussion(array $members)
    {
        $response = $this->send(
            $this->request('POST', '/api/posts', [
                'authenticatedAs' => 2,
                'json' => $members + [
                    'data' => [
                        'type' => 'posts',
                        'attributes' => ['content' => 'Hello'],
                        'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '2']]],
                    ],
                ],
            ])
        );

        $this->assertEquals(403, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, Post::query()->where('discussion_id', 2)->count());
    }
}
