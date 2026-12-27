<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\queue;

use Carbon\Carbon;
use Flarum\Queue\RoutingQueue;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\DatabaseQueue;
use PHPUnit\Framework\Attributes\Test;

/**
 * A job that is still running must not be handed to another worker: with
 * tries = 1, that worker records it as failed while the first one finishes it.
 */
class ReservedJobRetryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config('queue', ['driver' => 'database']);
    }

    protected function queue(): DatabaseQueue
    {
        $queue = $this->app()->getContainer()->make(Queue::class);
        $queue = $queue instanceof RoutingQueue ? $queue->getDriver() : $queue;

        $this->assertInstanceOf(DatabaseQueue::class, $queue);

        return $queue;
    }

    protected function reservedSecondsAgo(int $seconds): void
    {
        $now = Carbon::now()->getTimestamp();

        $this->prepareDatabase([
            'queue_jobs' => [
                ['id' => 1, 'queue' => 'default', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => $now - $seconds, 'available_at' => $now - $seconds, 'created_at' => $now - $seconds],
            ],
        ]);
    }

    #[Test]
    public function a_job_running_past_a_minute_is_not_handed_to_another_worker()
    {
        $this->reservedSecondsAgo(70);

        $this->assertNull($this->queue()->pop('default'));
    }

    #[Test]
    public function a_job_running_as_long_as_its_own_timeout_allows_is_not_handed_to_another_worker()
    {
        $this->reservedSecondsAgo(890);

        $this->assertNull($this->queue()->pop('default'));
    }

    #[Test]
    public function a_job_reserved_past_every_timeout_is_retried()
    {
        $this->reservedSecondsAgo(1000);

        $this->assertNotNull($this->queue()->pop('default'));
    }

    #[Test]
    public function the_retry_follows_a_longer_configured_timeout()
    {
        $this->setting('database-queue.timeout', '1200');
        $this->reservedSecondsAgo(1000);

        $this->assertNull($this->queue()->pop('default'));
    }
}
