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
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\SyncQueue;
use PHPUnit\Framework\Attributes\Test;
use Pusher\ApiErrorException;
use Pusher\Pusher;

/**
 * Without a queue worker pushes run inside the request that caused them, and
 * must not fail it when the websocket server isn't there.
 */
class UnreachableServerTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private int $attempts = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-realtime');

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'Public', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>First</p></t>'],
            ],
        ]);
    }

    private function failWith(\Throwable $failure): void
    {
        $container = $this->app()->getContainer();

        $queue = new SyncQueue();
        $queue->setContainer($container);
        $queue->setConnectionName('sync');
        $container->instance(Queue::class, $queue);

        $container->instance(Pusher::class, new class($failure, $this->attempts) extends Pusher {
            public function __construct(private \Throwable $failure, private int &$attempts)
            {
                parent::__construct('key', 'secret', 'app');
            }

            public function get(string $path, array $params = [], $associative = false)
            {
                $this->attempts++;

                throw $this->failure;
            }

            public function trigger($channels, string $event, $data, array $params = [], bool $already_encoded = false): object
            {
                $this->attempts++;

                throw $this->failure;
            }
        });
    }

    private function reply(): int
    {
        return $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'posts', 'attributes' => ['content' => 'A reply'], 'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]]]],
        ]))->getStatusCode();
    }

    private function unreachable(): ConnectException
    {
        return new ConnectException('cURL error 7: Failed to connect', new Request('GET', 'http://127.0.0.1:6001/apps/1/channels?auth_signature=abc'));
    }

    #[Test]
    public function a_reply_succeeds_when_the_server_cannot_be_reached(): void
    {
        $this->failWith($this->unreachable());

        $this->assertSame(201, $this->reply());
        $this->assertGreaterThan(0, $this->attempts);
    }

    #[Test]
    public function a_reply_succeeds_when_the_server_rejects_the_push(): void
    {
        $this->failWith(new ApiErrorException('Invalid auth signature provided.', 400));

        $this->assertSame(201, $this->reply());
        $this->assertGreaterThan(0, $this->attempts);
    }

    #[Test]
    public function a_discussion_can_be_started_when_the_server_cannot_be_reached(): void
    {
        $this->failWith($this->unreachable());

        $response = $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'discussions', 'attributes' => ['title' => 'A new one', 'content' => 'Hello there']]],
        ]));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function an_unreachable_server_is_tried_once_rather_than_by_every_request(): void
    {
        $this->failWith($this->unreachable());

        $this->assertSame(201, $this->reply());
        $this->assertSame(1, $this->attempts);

        $this->assertSame(201, $this->reply());
        $this->assertSame(1, $this->attempts);
    }
}
