<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\admin;

use Carbon\Carbon;
use Flarum\Queue\AbstractJob;
use Flarum\Queue\QueueFactory;
use Flarum\Queue\WorkerHeartbeat;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use PHPUnit\Framework\Attributes\Test;

class QueueHealthPayloadTest extends TestCase
{
    protected function tearDown(): void
    {
        $this->cache()->forget('flarum:schedule:last_run');
        $this->cache()->forget(WorkerHeartbeat::CACHE_KEY);

        parent::tearDown();
    }

    protected function cache(): Repository
    {
        return $this->app()->getContainer()->make('cache.store');
    }

    protected function payload(): array
    {
        $response = $this->send(
            $this->request('GET', '/admin', ['authenticatedAs' => 1])
        );

        preg_match('/<script id="flarum-json-payload" type="application\/json">(.+?)<\/script>/s', (string) $response->getBody(), $matches);

        $this->assertNotEmpty($matches, 'The admin page carried no JSON payload.');

        return json_decode(html_entity_decode($matches[1]), true);
    }

    protected function schedulerLastRan(?Carbon $at): void
    {
        $at ? $this->cache()->forever('flarum:schedule:last_run', $at) : $this->cache()->forget('flarum:schedule:last_run');
    }

    protected function job(string $queue, int $availableAt, ?int $reservedAt = null, ?int $createdAt = null): array
    {
        static $id = 0;

        return [
            'id' => ++$id,
            'queue' => $queue,
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => $reservedAt,
            'available_at' => $availableAt,
            'created_at' => $createdAt ?? $availableAt,
        ];
    }

    #[Test]
    public function scheduler_state_is_never_run_without_a_recorded_run()
    {
        $this->schedulerLastRan(null);

        $this->assertSame('never-run', $this->payload()['schedulerState']);
    }

    #[Test]
    public function scheduler_state_is_active_after_a_recent_run()
    {
        $this->schedulerLastRan(Carbon::now()->subMinute());

        $this->assertSame('active', $this->payload()['schedulerState']);
    }

    #[Test]
    public function scheduler_state_is_inactive_after_an_old_run()
    {
        $this->schedulerLastRan(Carbon::now()->subMinutes(10));

        $this->assertSame('inactive', $this->payload()['schedulerState']);
    }

    #[Test]
    public function backlog_is_null_on_the_sync_driver()
    {
        $this->assertNull($this->payload()['queueBacklog']);
    }

    #[Test]
    public function backlog_is_null_when_the_database_queue_is_empty()
    {
        $this->config('queue', ['driver' => 'database']);

        $this->assertNull($this->payload()['queueBacklog']);
    }

    #[Test]
    public function backlog_reports_a_job_waiting_five_minutes_and_its_queue()
    {
        $this->config('queue', ['driver' => 'database']);

        $now = Carbon::now()->getTimestamp();

        $this->prepareDatabase([
            'queue_jobs' => [
                $this->job('exports', $now - 900),
                $this->job('default', $now - 60),
            ],
        ]);

        $backlog = $this->payload()['queueBacklog'];

        $this->assertSame('exports', $backlog['queue']);
        $this->assertEqualsWithDelta(900, $backlog['age'], 5);
    }

    #[Test]
    public function backlog_is_null_while_no_job_has_waited_five_minutes()
    {
        $this->config('queue', ['driver' => 'database']);

        $now = Carbon::now()->getTimestamp();

        $this->prepareDatabase([
            'queue_jobs' => [
                $this->job('default', $now - 240),
            ],
        ]);

        $this->assertNull($this->payload()['queueBacklog']);
    }

    #[Test]
    public function backlog_age_counts_from_when_a_delayed_job_became_due()
    {
        $this->config('queue', ['driver' => 'database']);

        $now = Carbon::now()->getTimestamp();

        $this->prepareDatabase([
            'queue_jobs' => [
                $this->job('default', $now - 400, null, $now - 3600),
            ],
        ]);

        $this->assertEqualsWithDelta(400, $this->payload()['queueBacklog']['age'], 5);
    }

    #[Test]
    public function a_delayed_job_that_just_became_due_does_not_hide_an_older_backlog()
    {
        $this->config('queue', ['driver' => 'database']);

        $now = Carbon::now()->getTimestamp();

        $this->prepareDatabase([
            'queue_jobs' => [
                $this->job('default', $now - 10, null, $now - 3600),
                $this->job('default', $now - 900),
            ],
        ]);

        $this->assertEqualsWithDelta(900, $this->payload()['queueBacklog']['age'], 5);
    }

    #[Test]
    public function backlog_ignores_delayed_and_reserved_jobs()
    {
        $this->config('queue', ['driver' => 'database']);

        $now = Carbon::now()->getTimestamp();

        $this->prepareDatabase([
            'queue_jobs' => [
                $this->job('default', $now - 900, $now - 10),
                $this->job('default', $now + 3600),
            ],
        ]);

        $this->assertNull($this->payload()['queueBacklog']);
    }

    #[Test]
    public function backlog_ignores_paused_queues()
    {
        $this->config('queue', ['driver' => 'database']);

        $now = Carbon::now()->getTimestamp();

        $this->prepareDatabase([
            'queue_jobs' => [
                $this->job('mail', $now - 3600),
                $this->job('default', $now - 900),
            ],
        ]);

        $factory = $this->app()->getContainer()->make(Factory::class);
        $this->assertInstanceOf(QueueFactory::class, $factory);
        $factory->pause('flarum', 'mail');

        try {
            $this->assertSame('default', $this->payload()['queueBacklog']['queue']);

            $factory->pause('flarum', '*');

            $this->assertNull($this->payload()['queueBacklog']);
        } finally {
            $factory->resume('flarum', 'mail');
            $factory->resume('flarum', '*');
        }
    }

    #[Test]
    public function worker_is_not_active_without_a_record()
    {
        // Other tests run real workers, which leave a record in the shared file cache.
        $this->cache()->forget(WorkerHeartbeat::CACHE_KEY);

        $this->assertFalse($this->payload()['queueWorkerActive']);
    }

    #[Test]
    public function a_worker_asking_for_a_job_marks_the_worker_active()
    {
        $this->config('queue', ['driver' => 'database']);

        // The --once path, which queue:listen uses too: it never loops.
        $this->app()->getContainer()->make(Worker::class)
            ->runNextJob('flarum', 'default', new WorkerOptions());

        $this->assertTrue($this->payload()['queueWorkerActive']);
    }

    #[Test]
    public function a_record_that_has_run_out_is_not_active()
    {
        $this->cache()->forever(WorkerHeartbeat::CACHE_KEY, Carbon::now()->subSeconds(10)->getTimestamp());

        $this->assertFalse($this->payload()['queueWorkerActive']);
    }

    #[Test]
    public function a_running_job_keeps_the_worker_active_for_its_timeout()
    {
        $job = $this->createStub(Job::class);
        $job->method('timeout')->willReturn(900);

        $this->app()->getContainer()->make(WorkerHeartbeat::class)->processing($job);

        $this->assertGreaterThanOrEqual(Carbon::now()->getTimestamp() + 900, $this->cache()->get(WorkerHeartbeat::CACHE_KEY));
    }

    #[Test]
    public function a_job_without_its_own_timeout_keeps_the_worker_active_for_the_worker_timeout()
    {
        $heartbeat = $this->app()->getContainer()->make(WorkerHeartbeat::class);
        $heartbeat->workerTimeout(600);

        $heartbeat->processing($this->createStub(Job::class));

        $this->assertGreaterThanOrEqual(Carbon::now()->getTimestamp() + 600, $this->cache()->get(WorkerHeartbeat::CACHE_KEY));
    }

    #[Test]
    public function a_job_run_by_the_sync_driver_records_no_worker()
    {
        $this->cache()->forget(WorkerHeartbeat::CACHE_KEY);

        $this->app()->getContainer()->make(Queue::class)->push(new HeartbeatTestJob());

        $this->assertTrue(HeartbeatTestJob::$ran);
        $this->assertNull($this->cache()->get(WorkerHeartbeat::CACHE_KEY));
    }

    #[Test]
    public function each_worker_extends_the_record_at_most_once_a_minute()
    {
        $heartbeat = $this->app()->getContainer()->make(WorkerHeartbeat::class);

        $heartbeat->popping();
        $this->cache()->forget(WorkerHeartbeat::CACHE_KEY);
        $heartbeat->popping();

        $this->assertNull($this->cache()->get(WorkerHeartbeat::CACHE_KEY));

        Carbon::setTestNow(Carbon::now()->addSeconds(61));

        try {
            $heartbeat->popping();
        } finally {
            Carbon::setTestNow();
        }

        $this->assertNotNull($this->cache()->get(WorkerHeartbeat::CACHE_KEY));
    }
}

class HeartbeatTestJob extends AbstractJob
{
    public static bool $ran = false;

    public function handle(): void
    {
        static::$ran = true;
    }
}
