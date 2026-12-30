<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\posts;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Post\CommentPost;
use Flarum\Post\DiscussionRenamedPost;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class NumberingTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Existing', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 2, 'first_post_id' => 1, 'comment_count' => 2, 'last_post_id' => 2, 'last_post_number' => 4],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>One</p></t>'],
                ['id' => 2, 'number' => 4, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 2, 'type' => 'comment', 'content' => '<t><p>Four</p></t>'],
            ],
        ]);
    }

    #[Test]
    public function a_new_discussion_does_not_wait_for_another_still_being_created(): void
    {
        $db = $this->connection();

        if (! in_array($db->getDriverName(), ['mysql', 'mariadb'])) {
            $this->markTestSkipped('Only InnoDB locks the gaps between index entries.');
        }

        $other = $this->app()->getContainer()->make(ConnectionFactory::class)->make($db->getConfig(), 'other');
        $other->beginTransaction();

        try {
            $id = $other->table('discussions')->insertGetId(['title' => 'Uncommitted', 'created_at' => Carbon::now()]);
            $other->table('posts')->insert(['discussion_id' => $id, 'number' => 1, 'created_at' => Carbon::now(), 'type' => 'comment', 'content' => '']);

            $db->statement('SET SESSION innodb_lock_wait_timeout = 1');

            $response = $this->startDiscussion();
        } finally {
            $other->rollBack();
            $other->disconnect();
        }

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function a_reply_locks_its_discussion_before_it_is_numbered(): void
    {
        $db = $this->connection();

        if ($db->getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite allows one writer at a time.');
        }

        $outside = $db->transactionLevel();
        $queries = $levels = [];
        $db->listen(function (QueryExecuted $query) use ($db, &$queries, &$levels): void {
            $queries[] = strtolower($query->sql);
            $levels[] = $db->transactionLevel();
        });

        $response = $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => 1,
            'json' => ['data' => [
                'type' => 'posts',
                'attributes' => ['content' => 'A reply'],
                'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]],
            ]],
        ]));

        $body = (string) $response->getBody();
        $this->assertEquals(201, $response->getStatusCode(), $body);
        $this->assertEquals(5, json_decode($body, true)['data']['attributes']['number']);

        $insert = array_key_first(array_filter($queries, fn (string $sql): bool => (bool) preg_match('/^insert into ["`]\w*posts["`]/', $sql)));

        $this->assertNotNull($insert);
        $this->assertMatchesRegularExpression('/from ["`]\w*discussions["`] .*for update/', $queries[$insert - 1]);
        $this->assertSame([$outside + 1, $outside + 1], [$levels[$insert - 1], $levels[$insert]]);
    }

    /**
     * Updating them inside the transaction that creates the discussion would
     * deadlock an author starting two discussions at once.
     */
    #[Test]
    public function a_new_discussion_updates_its_author_once_its_transaction_has_committed(): void
    {
        $db = $this->connection();
        $outside = $db->transactionLevel();
        $levels = [];

        $db->listen(function (QueryExecuted $query) use ($db, &$levels): void {
            if (preg_match('/^update ["`]\w*users["`] set .*comment_count/i', $query->sql)) {
                $levels[] = $db->transactionLevel();
            }
        });

        $response = $this->startDiscussion();

        $this->assertEquals(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame([$outside], $levels);
        $this->assertEquals(1, User::find(1)->comment_count);
    }

    #[Test]
    public function posts_added_before_the_first_one_is_recorded_are_numbered_in_order(): void
    {
        $this->app();

        $discussion = new Discussion();
        $discussion->title = 'New';
        $discussion->user_id = 2;
        $discussion->created_at = Carbon::now();
        $discussion->save();

        $numbers = [];

        foreach ([$this->comment($discussion), $this->comment($discussion), DiscussionRenamedPost::reply($discussion->id, 2, 'Old', 'New')] as $post) {
            $post->save();
            $numbers[] = $post->number;
        }

        $this->assertSame([1, 2, 3], $numbers);
    }

    private function connection(): Connection
    {
        $db = $this->database();
        $this->assertInstanceOf(Connection::class, $db);

        return $db;
    }

    private function comment(Discussion $discussion): CommentPost
    {
        $post = new CommentPost();
        $post->discussion_id = $discussion->id;
        $post->user_id = 2;
        $post->created_at = Carbon::now();
        $post->setContentAttribute('Text', User::find(2));

        return $post;
    }

    private function startDiscussion(): ResponseInterface
    {
        return $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => 1,
            'json' => ['data' => [
                'type' => 'discussions',
                'attributes' => ['title' => 'New discussion', 'content' => 'First post'],
            ]],
        ]));
    }
}
