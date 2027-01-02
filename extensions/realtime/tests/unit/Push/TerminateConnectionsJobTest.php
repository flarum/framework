<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Push;

use Flarum\Realtime\Listener\TerminateRevokedConnections;
use Flarum\Realtime\Push\Jobs\TerminateConnectionsJob;
use Flarum\User\Event\LoggedOut;
use Flarum\User\User;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Events\Dispatcher;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\NullQueue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Pusher\Pusher;

final class TerminateConnectionsJobTest extends TestCase
{
    /** @var string[] */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $container = new Container();
        $pusher = new class extends Pusher {
            public function __construct()
            {
                parent::__construct('key', 'secret', 'app');
            }

            public function post(string $path, $body, array $params = [])
            {
                throw new RequestException('cURL error 56 for http://127.0.0.1/apps/1/users/2/terminate_connections?auth_signature=abc', new Request('POST', 'http://127.0.0.1/'));
            }
        };
        $container->instance(Pusher::class, $pusher);
        $container->instance(TerminateConnectionsJob::INLINE_CLIENT, $pusher);
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        parent::tearDown();
    }

    #[Test]
    public function on_the_sync_queue_a_failure_is_logged_without_the_signed_url(): void
    {
        $job = TerminateConnectionsJob::forUser(2);
        $job->setJob($this->createStub(SyncJob::class));

        $job($this->logger());

        $this->assertCount(1, $this->logged);
        $this->assertStringNotContainsString('auth_signature', $this->logged[0]);
    }

    #[Test]
    public function on_a_worker_a_failure_is_thrown_so_the_job_is_retried(): void
    {
        $job = TerminateConnectionsJob::forUser(2);
        $job->setJob($this->createStub(QueueJob::class));

        // The worker logs it, and keeps it in the failed jobs table, so it must
        // not carry the signed URL.
        $this->expectExceptionObject(new \RuntimeException('Could not terminate the websocket connections of user 2 (GuzzleHttp\Exception\RequestException).'));

        $job($this->logger());
    }

    #[Test]
    public function only_a_worker_uses_the_client_that_retries(): void
    {
        $container = Container::getInstance();
        $used = [];
        foreach ([Pusher::class => 'retrying', TerminateConnectionsJob::INLINE_CLIENT => 'inline'] as $binding => $name) {
            $container->instance($binding, new class($name, $used) extends Pusher {
                /** @param string[] $used */
                public function __construct(private readonly string $name, private array &$used)
                {
                    parent::__construct('key', 'secret', 'app');
                }

                public function post(string $path, $body, array $params = [])
                {
                    $this->used[] = $this->name;

                    return (object) [];
                }
            });
        }

        $sync = TerminateConnectionsJob::forToken(5);
        $sync->setJob($this->createStub(SyncJob::class));
        $sync($this->logger());

        $worker = TerminateConnectionsJob::forToken(5);
        $worker->setJob($this->createStub(QueueJob::class));
        $worker($this->logger());

        $this->assertSame(['inline', 'retrying'], $used);
    }

    #[Test]
    public function a_queue_that_fails_does_not_interrupt_logging_out(): void
    {
        $events = new Dispatcher();
        $queue = new class extends NullQueue {
            public function push($job, $data = '', $queue = null)
            {
                throw new \RuntimeException('Queue backend unreachable');
            }
        };

        (new TerminateRevokedConnections($queue, $this->logger()))->subscribe($events);

        $user = new User();
        $user->id = 2;
        $events->dispatch(new LoggedOut($user, true));

        $this->assertCount(1, $this->logged);
    }

    private function logger(): AbstractLogger
    {
        $logged = &$this->logged;

        return new class($logged) extends AbstractLogger {
            /** @param string[] $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = (string) $message;
            }
        };
    }
}
