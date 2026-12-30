<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Push;

use Flarum\Realtime\Push\Jobs\BroadcastAssetsRevisionJob;
use Flarum\Realtime\Push\Jobs\TerminateConnectionsJob;
use Flarum\Realtime\Push\Middleware\ContainInlineFailures;
use Flarum\Realtime\Push\ServerReachability;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Queue\Jobs\SyncJob;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Pusher\ApiErrorException;

final class ContainInlineFailuresTest extends TestCase
{
    /** @var string[] */
    private array $logged = [];

    private int $runs = 0;

    private ContainInlineFailures $middleware;

    protected function setUp(): void
    {
        parent::setUp();

        $this->middleware = new ContainInlineFailures(new ServerReachability(new Repository(new ArrayStore()), new class($this->logged) extends AbstractLogger {
            /** @param string[] $logged */
            public function __construct(private array &$logged)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = (string) $message;
            }
        }));
    }

    /**
     * @param class-string<QueueJob> $queueJob
     */
    private function runJob(string $queueJob, ?\Throwable $failure = null): void
    {
        $job = new BroadcastAssetsRevisionJob();
        $job->setJob($this->createStub($queueJob));

        $this->middleware->handle($job, function () use ($failure): void {
            $this->runs++;

            if ($failure) {
                throw $failure;
            }
        });
    }

    private function unreachable(): ConnectException
    {
        return new ConnectException('cURL error 7 for http://127.0.0.1/apps/1/channels?auth_signature=abc', new Request('GET', 'http://127.0.0.1/'), null, ['errno' => 7]);
    }

    #[Test]
    public function on_the_sync_queue_a_failure_is_logged_without_the_signed_url(): void
    {
        $this->runJob(SyncJob::class, $this->unreachable());

        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('cURL error 7', $this->logged[0]);
        $this->assertStringNotContainsString('auth_signature', $this->logged[0]);
    }

    #[Test]
    public function on_the_sync_queue_an_unreachable_server_is_then_left_alone(): void
    {
        $this->runJob(SyncJob::class, $this->unreachable());
        $this->runJob(SyncJob::class);

        $this->assertSame(1, $this->runs);
    }

    #[Test]
    public function a_server_that_rejects_a_push_is_still_there(): void
    {
        $this->runJob(SyncJob::class, new ApiErrorException('Rejected', 400));
        $this->runJob(SyncJob::class);

        $this->assertSame(2, $this->runs);
        $this->assertStringContainsString('status 400', $this->logged[0]);
    }

    /**
     * @return array<string, array{\Throwable, bool}>
     */
    public static function failures(): array
    {
        $request = new Request('POST', 'http://127.0.0.1/');

        return [
            'wrapped by the SDK' => [new ApiErrorException('cURL error 7', 0, new ConnectException('cURL error 7', $request)), true],
            'wrapped by an SDK before 7.3' => [new ApiErrorException('cURL error 7'), true],
            'a proxy without a server behind it' => [new ApiErrorException('Bad Gateway', 502), true],
            'reset after connecting' => [new RequestException('cURL error 56', $request), false],
            'an endless redirect' => [new TooManyRedirectsException('Too many redirects', $request, new Response(302)), false],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function only_a_server_that_cannot_be_reached_is_left_alone(\Throwable $failure, bool $leftAlone): void
    {
        $this->runJob(SyncJob::class, $failure);
        $this->runJob(SyncJob::class);

        $this->assertSame($leftAlone ? 1 : 2, $this->runs);
    }

    #[Test]
    public function on_a_worker_a_failure_is_left_to_the_queue(): void
    {
        $this->runJob(SyncJob::class, $this->unreachable());

        $this->expectException(ConnectException::class);

        $this->runJob(QueueJob::class, $this->unreachable());
    }

    #[Test]
    public function a_failure_that_is_not_the_servers_is_not_hidden(): void
    {
        $this->expectException(\LogicException::class);

        $this->runJob(SyncJob::class, new \LogicException('A bug'));
    }

    /**
     * Skipping one would leave a revoked session receiving pushes.
     */
    #[Test]
    public function terminating_connections_is_never_skipped(): void
    {
        $this->assertNotContains(ContainInlineFailures::class, TerminateConnectionsJob::forUser(2)->middleware());
    }
}
