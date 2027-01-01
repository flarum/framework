<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Pusher\Tests\integration;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Pusher\SendNewPostJob;
use Flarum\Pusher\SendPusherNotificationsJob;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Pusher\Pusher;

class PushTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private const READERS = 10;

    /** @var array<int, array{method: string, body: array<string, mixed>|null, timeout: float|int|null, transactions: int}> */
    private array $requests = [];

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-likes', 'flarum-pusher');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'author', 'email' => 'author@machine.local', 'is_email_confirmed' => 1],
            ],
            Tag::class => [
                ['id' => 7, 'name' => 'Cats', 'slug' => 'cats', 'position' => 1],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Existing', 'created_at' => Carbon::now(), 'last_posted_at' => Carbon::now(), 'user_id' => 3, 'first_post_id' => 1, 'comment_count' => 1],
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => 7],
            ],
            Post::class => [
                ['id' => 1, 'number' => 1, 'discussion_id' => 1, 'created_at' => Carbon::now(), 'user_id' => 3, 'type' => 'comment', 'content' => '<t><p>First</p></t>'],
            ],
        ]);
    }

    protected function allowedRepeatedQueries(): array
    {
        $grammar = $this->database()->getQueryGrammar();

        return [
            // Each connected member is asked about the post in turn, as what
            // they can see depends on who they are.
            'from '.$grammar->wrapTable('posts').' where '.$grammar->wrap('posts.discussion_id').' in (select '.$grammar->wrap('discussions.id'),
        ];
    }

    private function saveKeys(): void
    {
        $this->setting('flarum-pusher.app_id', '1');
        $this->setting('flarum-pusher.app_key', 'key');
        $this->setting('flarum-pusher.app_secret', 'secret');

        // Saved empty by the settings page when they aren't filled in.
        $this->setting('flarum-pusher.app_cluster', '');
        $this->setting('flarum-pusher.server_hostname', '');
    }

    /**
     * Keeps the SDK and the extension's settings for it, and only replaces what
     * is at the other end.
     *
     * @param string[] $connected channels someone is subscribed to
     */
    private function servePusher(string $behaviour = 'ok', array $connected = []): void
    {
        $container = $this->app()->getContainer();

        $this->log = new TestHandler();
        $container->make(LoggerInterface::class)->pushHandler($this->log);

        $client = new Client(['handler' => function (RequestInterface $request, array $options) use ($behaviour, $connected): PromiseInterface {
            $this->requests[] = [
                'method' => $request->getMethod(),
                'body' => json_decode((string) $request->getBody(), true),
                'timeout' => $options['timeout'] ?? null,
                'transactions' => $this->database()->transactionLevel(),
            ];

            return match ($behaviour) {
                'ok' => Create::promiseFor(new Response(200, [], (string) json_encode([
                    'channels' => (object) array_fill_keys($connected, (object) []),
                ]))),
                'refused' => Create::rejectionFor(new ConnectException("cURL error 7: Failed to connect for {$request->getUri()}", $request, null, ['errno' => 7])),
                'hanging' => Create::rejectionFor(new ConnectException("cURL error 28: Operation timed out for {$request->getUri()}", $request, null, ['errno' => 28])),
                'wrong secret' => Create::promiseFor(new Response(401, [], 'Invalid signature')),
                'over quota' => Create::promiseFor(new Response(403, [], 'Account over quota')),
            };
        }]);

        $container->extend(Pusher::class, function (Pusher $pusher) use ($client): Pusher {
            $settings = $pusher->getSettings();

            return new Pusher($settings['auth_key'], $settings['secret'], $settings['app_id'], $settings, $client);
        });
    }

    private function reply(): int
    {
        return $this->send($this->request('POST', '/api/posts', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'posts', 'attributes' => ['content' => 'A reply'], 'relationships' => ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]]]],
        ]))->getStatusCode();
    }

    private function startDiscussion(): int
    {
        return $this->send($this->request('POST', '/api/discussions', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'discussions', 'attributes' => ['title' => 'A new one', 'content' => 'Hello there'], 'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '7']]]]]],
        ]))->getStatusCode();
    }

    private function like(): int
    {
        return $this->send($this->request('PATCH', '/api/posts/1', [
            'authenticatedAs' => 1,
            'json' => ['data' => ['type' => 'posts', 'id' => '1', 'attributes' => ['isLiked' => true]]],
        ]))->getStatusCode();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function pushed(string $event): array
    {
        $bodies = array_column(array_filter($this->requests, fn (array $request): bool => $request['method'] === 'POST'), 'body');

        return array_map(fn (array $body): array => [
            'channels' => $body['channels'] ?? [$body['channel']],
            'data' => json_decode($body['data'], true),
        ], array_values(array_filter($bodies, fn (array $body): bool => $body['name'] === $event)));
    }

    public static function failures(): array
    {
        return [
            'refused' => ['refused', 'Could not reach Pusher'],
            'hanging' => ['hanging', 'Could not reach Pusher'],
            'wrong secret' => ['wrong secret', 'Invalid signature'],
            'over quota' => ['over quota', 'Account over quota'],
        ];
    }

    #[Test]
    public function new_posts_and_notifications_are_pushed(): void
    {
        $this->saveKeys();
        $this->servePusher();

        $this->assertSame(201, $this->reply());
        $this->assertSame(201, $this->startDiscussion());
        $this->assertSame(200, $this->like());

        [$reply, $discussion] = $this->pushed('newPost');
        $newDiscussionId = Discussion::query()->where('title', 'A new one')->value('id');

        $this->assertSame(['public'], $reply['channels']);
        $this->assertSame(1, $reply['data']['discussionId']);
        $this->assertSame([7], $reply['data']['tagIds']);
        $this->assertSame($newDiscussionId, $discussion['data']['discussionId']);
        $this->assertSame([7], $discussion['data']['tagIds']);
        $this->assertSame([['private-user3']], array_column($this->pushed('notification'), 'channels'));
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_reply_succeeds_when_the_push_fails(string $behaviour, string $logged): void
    {
        $this->saveKeys();
        $this->servePusher($behaviour);

        $this->assertSame(201, $this->reply());
        $this->assertNotEmpty($this->requests);
        $this->assertLogged($logged);
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_discussion_is_saved_when_the_push_fails(string $behaviour, string $logged): void
    {
        $this->saveKeys();
        $this->servePusher($behaviour);

        $this->assertSame(201, $this->startDiscussion());
        $this->assertSame(1, Discussion::query()->where('title', 'A new one')->count());
        $this->assertLogged($logged);
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_like_succeeds_when_the_push_fails(string $behaviour, string $logged): void
    {
        $this->saveKeys();
        $this->servePusher($behaviour);

        $this->assertSame(200, $this->like());
        $this->assertLogged($logged);
    }

    private function assertLogged(string $expected): void
    {
        $messages = implode("\n", array_map(fn ($record): string => $record->message, $this->log->getRecords()));

        $this->assertStringContainsString($expected, $messages);
        $this->assertStringNotContainsString('auth_signature', $messages);
    }

    #[Test]
    public function a_hanging_pusher_is_given_seconds_and_then_left_alone(): void
    {
        $this->saveKeys();
        $this->servePusher('hanging');

        $this->assertSame(201, $this->reply());
        $this->assertSame(201, $this->reply());
        $this->assertSame(200, $this->like());

        $this->assertCount(1, $this->requests);
        $this->assertLessThanOrEqual(5, $this->requests[0]['timeout']);
        $this->assertGreaterThan(0, $this->requests[0]['timeout']);
    }

    #[Test]
    public function a_discussion_is_pushed_once_it_is_committed(): void
    {
        $this->saveKeys();
        $this->servePusher();
        $outside = $this->database()->transactionLevel();

        $this->assertSame(201, $this->startDiscussion());
        $this->assertSame([$outside], array_column($this->requests, 'transactions'));
    }

    #[Test]
    public function pushes_continue_after_pusher_rejected_one(): void
    {
        $this->saveKeys();
        $this->servePusher('over quota');

        $this->reply();
        $this->reply();

        $this->assertCount(2, $this->requests);
    }

    #[Test]
    public function nothing_is_pushed_until_the_keys_are_saved(): void
    {
        $this->servePusher();

        $this->assertSame(201, $this->reply());
        $this->assertSame(201, $this->startDiscussion());
        $this->assertSame(200, $this->like());

        $this->assertSame([], $this->requests);
        $this->assertSame([], $this->log->getRecords());
    }

    #[Test]
    public function browsers_get_the_app_key(): void
    {
        $this->saveKeys();

        $this->assertSame('key', $this->servedAppKey());
    }

    #[Test]
    public function browsers_get_no_app_key_while_another_key_is_missing(): void
    {
        $this->setting('flarum-pusher.app_key', 'key');

        $this->assertNull($this->servedAppKey());
    }

    private function servedAppKey(): ?string
    {
        $response = $this->send($this->request('GET', '/api'));

        return json_decode((string) $response->getBody(), true)['data']['attributes']['pusherKey'];
    }

    #[Test]
    public function a_private_channel_is_refused_until_the_keys_are_saved(): void
    {
        $this->assertSame(403, $this->authorizeChannel());
    }

    #[Test]
    public function members_can_join_their_own_channel(): void
    {
        $this->saveKeys();

        $this->assertSame(200, $this->authorizeChannel());
    }

    private function authorizeChannel(): int
    {
        return $this->send($this->request('POST', '/api/pusher/auth', [
            'authenticatedAs' => 2,
            'json' => ['channel_name' => 'private-user2', 'socket_id' => '123.456'],
        ]))->getStatusCode();
    }

    #[Test]
    public function every_eligible_member_is_reached_when_there_are_over_a_hundred(): void
    {
        $eligible = range(101, 305);
        $ineligible = range(401, 406);

        $this->prepareDatabase([
            User::class => array_map(
                fn (int $id): array => ['id' => $id, 'username' => "member$id", 'email' => "member$id@machine.local", 'is_email_confirmed' => 1],
                [...$eligible, ...$ineligible]
            ),
            Group::class => [
                ['id' => self::READERS, 'name_singular' => 'Reader', 'name_plural' => 'Readers', 'is_hidden' => 0],
            ],
            'group_user' => array_map(fn (int $id): array => ['user_id' => $id, 'group_id' => self::READERS], $eligible),
        ]);

        $this->saveKeys();
        $this->servePusher(connected: array_map(fn (int $id): string => "private-user$id", [...$ineligible, ...$eligible]));

        $this->database()->table('group_permission')->where('permission', 'viewForum')->update(['group_id' => self::READERS]);

        $this->assertSame(201, $this->reply());

        $batches = array_column($this->pushed('newPost'), 'channels');
        $this->assertSame([100, 100, 5], array_map(count(...), $batches));
        $this->assertEqualsCanonicalizing(array_map(fn (int $id): string => "private-user$id", $eligible), array_merge(...$batches));
    }

    /**
     * Retrying and the list of failed jobs only work for jobs that fail.
     */
    #[Test]
    public function a_queue_worker_fails_the_jobs_it_could_not_push(): void
    {
        $this->config('queue', ['driver' => 'database']);
        $this->saveKeys();
        $this->servePusher('wrong secret');

        $this->assertSame(201, $this->reply());
        $this->assertSame(200, $this->like());
        $this->assertSame([], $this->requests);

        $failed = [];
        $this->app()->getContainer()->make('events')->listen(JobFailed::class, function (JobFailed $event) use (&$failed): void {
            $failed[$event->job->resolveName()] = $event->exception->getMessage();
        });

        $worker = $this->app()->getContainer()->make(Worker::class);

        while ($this->database()->table('queue_jobs')->exists()) {
            $worker->runNextJob('flarum', 'default', new WorkerOptions(maxTries: 1));
        }

        $this->assertCount(2, $this->requests);
        $this->assertSame([
            SendNewPostJob::class => 'Invalid signature',
            SendPusherNotificationsJob::class => 'Invalid signature',
        ], $failed);
    }
}
