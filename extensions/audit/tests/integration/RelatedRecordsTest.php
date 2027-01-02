<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Audit\Tests\integration;

use Flarum\Audit\AuditLog;
use Flarum\Audit\Testing\TestCase;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class RelatedRecordsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const int PUBLIC_DISCUSSION = 10;
    private const int HIDDEN_DISCUSSION = 11;
    private const int PRIVATE_DISCUSSION = 12;

    private const int PUBLIC_POST = 100;
    private const int HIDDEN_POST = 101;
    private const int POST_IN_HIDDEN_DISCUSSION = 110;
    private const int POST_IN_PRIVATE_DISCUSSION = 120;

    public function setUp(): void
    {
        parent::setUp();

        $this->setting('flarum-audit.limitedActions', '');

        $date = '2022-01-01 12:00:00';
        $discussion = fn (int $id, string $title, array $attributes = []): array => [
            'id' => $id, 'title' => $title, 'user_id' => 3, 'created_at' => $date, 'comment_count' => 1, ...$attributes,
        ];
        $post = fn (int $id, int $discussionId, int $number, string $content, array $attributes = []): array => [
            'id' => $id, 'discussion_id' => $discussionId, 'number' => $number, 'user_id' => 3, 'type' => 'comment',
            'content' => "<t><p>$content</p></t>", 'created_at' => $date, ...$attributes,
        ];

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'author', 'email' => 'author@machine.local', 'is_email_confirmed' => 1],
            ],
            Discussion::class => [
                $discussion(self::PUBLIC_DISCUSSION, 'Public title'),
                $discussion(self::HIDDEN_DISCUSSION, 'Hidden title', ['hidden_at' => $date]),
                $discussion(self::PRIVATE_DISCUSSION, 'Private title', ['is_private' => true]),
            ],
            Post::class => [
                $post(self::PUBLIC_POST, self::PUBLIC_DISCUSSION, 1, 'Public content'),
                $post(self::HIDDEN_POST, self::PUBLIC_DISCUSSION, 2, 'Hidden content', ['hidden_at' => $date]),
                $post(self::POST_IN_HIDDEN_DISCUSSION, self::HIDDEN_DISCUSSION, 1, 'Content of the hidden discussion'),
                $post(self::POST_IN_PRIVATE_DISCUSSION, self::PRIVATE_DISCUSSION, 1, 'Content of the private discussion'),
            ],
            'audit_log' => [
                $this->entry(1, self::PUBLIC_DISCUSSION, self::PUBLIC_POST),
                $this->entry(2, self::PUBLIC_DISCUSSION, self::HIDDEN_POST),
                $this->entry(3, self::HIDDEN_DISCUSSION, self::POST_IN_HIDDEN_DISCUSSION),
                $this->entry(4, self::PRIVATE_DISCUSSION, self::POST_IN_PRIVATE_DISCUSSION),
                ['payload' => json_encode([
                    'discussion_id' => self::PUBLIC_DISCUSSION,
                    'new_discussion_id' => self::HIDDEN_DISCUSSION,
                ])] + $this->entry(5, 0, 0),
                ['payload' => json_encode(['user_id' => 3])] + $this->entry(6, 0, 0),
                ['payload' => null] + $this->entry(7, 0, 0),
            ],
            'group_user' => [
                ['user_id' => 2, 'group_id' => Group::MODERATOR_ID],
            ],
        ]);
    }

    private function entry(int $id, int $discussionId, int $postId): array
    {
        return [
            'id' => $id,
            'actor_id' => 1,
            'client' => 'session',
            'ip_address' => '192.168.1.20',
            'action' => 'post.revised',
            'payload' => json_encode(['discussion_id' => $discussionId, 'post_id' => $postId]),
            'created_at' => '2022-01-01 12:00:00',
        ];
    }

    private function grant(string ...$permissions): void
    {
        $this->app();
        $this->database()->table('group_permission')->where('group_id', Group::MODERATOR_ID)->delete();
        $this->database()->table('group_permission')->insert(array_map(
            fn (string $permission): array => ['group_id' => Group::MODERATOR_ID, 'permission' => $permission],
            $permissions
        ));
    }

    /**
     * @return array{entries: array<int, array>, included: string[], body: string}
     */
    private function fetchLog(int $actorId = 2, array $query = []): array
    {
        $response = $this->send(
            $this->request('GET', '/api/audit', ['authenticatedAs' => $actorId])->withQueryParams($query)
        );
        $body = $response->getBody()->getContents();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        $document = json_decode($body, true);

        return [
            'entries' => Arr::keyBy($document['data'], 'id'),
            'included' => array_map(fn (array $record): string => $record['type'].'/'.$record['id'], $document['included'] ?? []),
            'body' => $body,
        ];
    }

    public static function auditPermissions(): array
    {
        return [
            'limited' => ['flarum-audit.viewLimited'],
            'full' => ['flarum-audit.view'],
        ];
    }

    #[Test]
    #[DataProvider('auditPermissions')]
    public function records_the_actor_may_not_see_are_left_out(string $permission)
    {
        $this->grant($permission);

        $log = $this->fetchLog();

        $this->assertCount(7, $log['entries']);

        foreach (['Hidden title', 'Private title', 'Hidden content', 'Content of the hidden', 'Content of the private'] as $secret) {
            $this->assertStringNotContainsString($secret, $log['body']);
        }

        $relation = fn (int $entry, string $name) => Arr::get($log['entries'][$entry], "relationships.$name.data.id");

        $this->assertEquals(self::PUBLIC_DISCUSSION, $relation(2, 'discussion'));
        $this->assertNull($relation(2, 'post'));
        $this->assertNull($relation(3, 'discussion'));
        $this->assertNull($relation(3, 'post'));
        $this->assertNull($relation(4, 'discussion'));
        $this->assertNull($relation(4, 'post'));
        $this->assertNull($relation(5, 'newDiscussion'));

        $this->assertEquals(
            ['discussion_id' => self::PRIVATE_DISCUSSION, 'post_id' => self::POST_IN_PRIVATE_DISCUSSION],
            $log['entries'][4]['attributes']['payload']
        );
    }

    #[Test]
    #[DataProvider('auditPermissions')]
    public function records_the_actor_may_see_are_included(string $permission)
    {
        $this->grant($permission);

        $log = $this->fetchLog();

        $this->assertStringContainsString('Public title', $log['body']);
        $this->assertStringContainsString('Public content', $log['body']);
        $this->assertContains('users/3', $log['included']);
        $this->assertEquals('3', Arr::get($log['entries'][6], 'relationships.user.data.id'));
        $this->assertNull(Arr::get($log['entries'][7], 'relationships.discussion.data'));
    }

    #[Test]
    public function an_actor_who_may_see_hidden_records_gets_them()
    {
        $this->grant('flarum-audit.viewLimited', 'discussion.hide', 'discussion.hidePosts');

        $log = $this->fetchLog();

        $this->assertStringContainsString('Hidden title', $log['body']);
        $this->assertStringContainsString('Hidden content', $log['body']);
        $this->assertEquals(self::HIDDEN_DISCUSSION, Arr::get($log['entries'][5], 'relationships.newDiscussion.data.id'));
        $this->assertStringNotContainsString('Private title', $log['body']);
    }

    #[Test]
    public function nested_includes_leave_out_what_the_actor_may_not_see()
    {
        $this->grant('flarum-audit.viewLimited');
        $this->database()->table('discussions')->where('id', self::PUBLIC_DISCUSSION)->update([
            'first_post_id' => self::PUBLIC_POST,
            'last_post_id' => self::HIDDEN_POST,
        ]);

        $log = $this->fetchLog(2, ['include' => 'discussion.lastPost,discussion.firstPost,post.discussion']);

        $this->assertContains('posts/'.self::PUBLIC_POST, $log['included']);
        $this->assertStringNotContainsString('Hidden content', $log['body']);
        $this->assertStringNotContainsString('Hidden title', $log['body']);
    }

    #[Test]
    #[DataProvider('auditPermissions')]
    public function a_user_the_actor_may_not_see_is_left_out(string $permission)
    {
        $this->grant($permission);
        $this->database()->table('group_permission')->where('permission', 'viewForum')->delete();

        $log = $this->fetchLog();

        $this->assertNotContains('users/3', $log['included']);
        $this->assertNull(Arr::get($log['entries'][6], 'relationships.user.data'));
        $this->assertEquals(['user_id' => 3], $log['entries'][6]['attributes']['payload']);
    }

    #[Test]
    public function an_entry_can_be_converted_to_an_array()
    {
        $this->app();

        $entry = AuditLog::query()->findOrFail(6)->toArray();

        $this->assertEquals('post.revised', $entry['action']);
        $this->assertEquals(['user_id' => 3], $entry['payload']);
    }

    /**
     * An admin's permissions on each user depend on that user's groups. The test
     * case itself fails a request that runs one query per record.
     */
    #[Test]
    public function the_groups_of_the_users_in_the_log_are_loaded_together()
    {
        $this->app();

        $rows = [];
        foreach (range(301, 310) as $id) {
            foreach ([0, 100, 200] as $offset) {
                $rows['users'][] = ['id' => $id + $offset, 'username' => 'user'.($id + $offset), 'email' => ($id + $offset).'@machine.local', 'password' => '', 'is_email_confirmed' => 1];
            }
            $rows['posts'][] = ['id' => $id, 'discussion_id' => self::PUBLIC_DISCUSSION, 'number' => $id, 'user_id' => $id, 'type' => 'comment', 'content' => '<t><p>A</p></t>', 'created_at' => '2022-01-01 12:00:00'];
            $rows['audit_log'][] = [
                'actor_id' => $id + 100,
                'payload' => json_encode(['post_id' => $id, 'user_id' => $id + 200]),
            ] + $this->entry($id, 0, 0);
        }
        foreach ($rows as $table => $values) {
            $this->database()->table($table)->insert($values);
        }

        $log = $this->fetchLog(1, ['page' => ['limit' => 50]]);

        $this->assertCount(17, $log['entries']);
        $this->assertContains('users/301', $log['included']);
        $this->assertContains('users/401', $log['included']);
        $this->assertContains('users/501', $log['included']);
    }

    #[Test]
    public function more_entries_take_no_more_queries()
    {
        $this->grant('flarum-audit.viewLimited');
        // The first request also loads settings and permissions, which are then cached.
        $this->fetchLog();

        $few = $this->countQueries(fn (): array => $this->fetchLog(2, ['page' => ['limit' => 50]]));

        $rows = [];
        foreach (range(1, 20) as $i) {
            $rows['discussions'][] = ['id' => 200 + $i, 'title' => "More $i", 'slug' => "more-$i", 'user_id' => 3, 'created_at' => '2022-01-01 12:00:00', 'comment_count' => 1];
            $rows['posts'][] = ['id' => 200 + $i, 'discussion_id' => 200 + $i, 'number' => 1, 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>More</p></t>', 'created_at' => '2022-01-01 12:00:00'];
            $rows['audit_log'][] = $this->entry(200 + $i, 200 + $i, 200 + $i);
        }
        foreach ($rows as $table => $values) {
            $this->database()->table($table)->insert($values);
        }

        $many = $this->countQueries(fn () => $this->assertCount(27, $this->fetchLog(2, ['page' => ['limit' => 50]])['entries']));

        $this->assertEquals($few, $many);
    }

    private function countQueries(callable $callback): int
    {
        /** @var ConnectionInterface $db */
        $db = $this->database();
        $db->flushQueryLog();
        $db->enableQueryLog();

        $callback();

        $db->disableQueryLog();

        return count($db->getQueryLog());
    }
}
