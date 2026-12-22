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
use Flarum\Realtime\Push\Audience;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\SyncQueue;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Pusher\Pusher;

/**
 * Without a queue worker pushes run inside the request that caused them, and
 * must not fail it when the websocket server isn't there.
 */
class UnreachableServerTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /** @var string[] */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-realtime');

        $this->prepareDatabase([
            Discussion::class => [
                ['id' => 1, 'title' => 'Public', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 1, 'comment_count' => 1],
                ['id' => 2, 'title' => 'Hidden', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 1, 'first_post_id' => 2, 'comment_count' => 1, 'hidden_at' => Carbon::now()],
            ],
            User::class => [
                $this->normalUser(), // id 2
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 1, 'type' => 'comment', 'content' => '<t><p>First</p></t>'],
            ],
        ]);
    }

    /**
     * The real SDK over a stand-in transport: it reports a failed GET and a
     * failed POST differently.
     *
     * @param callable(RequestInterface): (ResponseInterface|\Throwable) $server
     */
    private function serve(callable $server): void
    {
        $container = $this->app()->getContainer();

        $queue = new SyncQueue();
        $queue->setContainer($container);
        $queue->setConnectionName('sync');
        $container->instance(Queue::class, $queue);

        $client = new Client(['handler' => function (RequestInterface $request) use ($server) {
            $this->requests[] = $request->getMethod().' '.basename($request->getUri()->getPath());
            $answer = $server($request);

            return $answer instanceof \Throwable ? Create::rejectionFor($answer) : Create::promiseFor($answer);
        }]);

        $container->instance(Pusher::class, new Pusher('key', 'secret', '1', ['host' => '127.0.0.1', 'port' => 6001, 'scheme' => 'http'], $client));
    }

    private function isOwnState(RequestInterface $request): bool
    {
        return str_contains((string) $request->getBody(), '"name":"own');
    }

    private function reply(): int
    {
        return $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'posts', 'attributes' => ['content' => 'A reply'], 'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]]]],
        ]))->getStatusCode();
    }

    private function unreachable(RequestInterface $request): ConnectException
    {
        return new ConnectException('cURL error 7: Failed to connect', $request, null, ['errno' => 7]);
    }

    #[Test]
    public function a_reply_succeeds_when_the_server_cannot_be_reached(): void
    {
        $this->serve($this->unreachable(...));

        $this->assertSame(201, $this->reply());
        $this->assertCount(1, $this->requests);

        // The next one doesn't wait on it again.
        $this->assertSame(201, $this->reply());
        $this->assertCount(1, $this->requests);
    }

    #[Test]
    public function a_discussion_can_be_started_when_the_server_cannot_be_reached(): void
    {
        $this->serve($this->unreachable(...));

        $response = $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'discussions', 'attributes' => ['title' => 'A new one', 'content' => 'Hello there']]],
        ]));

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    /**
     * Own state is pushed first and contains its own failures, so it has to
     * succeed for the reply's broadcast to be the one that fails.
     */
    #[Test]
    public function a_reply_succeeds_when_finding_who_is_connected_fails(): void
    {
        $this->serve(fn (RequestInterface $request) => $this->isOwnState($request) ? new Response(200, [], '{}') : $this->unreachable($request));

        $this->assertSame(201, $this->reply());
        $this->assertContains('GET channels', $this->requests);
    }

    #[Test]
    public function a_reply_succeeds_when_the_server_rejects_the_push(): void
    {
        $this->serve(fn () => new Response(400, [], '{"error":"Invalid auth signature provided."}'));

        $this->assertSame(201, $this->reply());
        $this->assertContains('GET channels', $this->requests);
    }

    #[Test]
    public function a_server_lost_midway_is_not_waited_on_for_every_member(): void
    {
        $this->serve(fn (RequestInterface $request) => match (true) {
            $this->isOwnState($request) => new Response(200, [], '{}'),
            $request->getMethod() === 'GET' => new Response(200, [], '{"channels":{"private-user=1":{},"private-user=2":{}}}'),
            default => $this->unreachable($request),
        });

        $this->assertSame(201, $this->reply());

        $afterLookup = array_slice($this->requests, (int) array_search('GET channels', $this->requests) + 1);
        $this->assertSame(['POST events'], $afterLookup);
    }

    /**
     * Audience is asked from inside the request, whatever the queue.
     */
    #[Test]
    public function asking_who_is_connected_starts_and_respects_the_pause(): void
    {
        $this->serve($this->unreachable(...));

        $audience = $this->app()->getContainer()->make(Audience::class);
        $discussion = Discussion::query()->findOrFail(2);

        $this->assertNull($audience->snapshot($discussion));
        $this->assertNull($audience->snapshot($discussion));
        $this->assertCount(1, $this->requests);
    }
}
