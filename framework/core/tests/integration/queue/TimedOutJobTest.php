<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\queue;

use Flarum\Queue\AbstractJob;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\TimeoutExceededException;
use PHPUnit\Framework\Attributes\Test;

class TimedOutJobTest extends TestCase
{
    /**
     * A real worker then kills itself, which a test can only imitate.
     */
    #[Test]
    public function a_job_that_times_out_in_a_transaction_is_recorded_as_failed()
    {
        $this->config('queue', ['driver' => 'database']);

        $container = $this->app()->getContainer();
        $db = $this->database();

        // As the queue:work command does.
        $container->make('events')->listen(JobFailed::class, fn (JobFailed $event) => $container->make('queue.failer')->log(
            $event->connectionName,
            $event->job->getQueue(),
            $event->job->getRawBody(),
            $event->exception
        ));

        // The test's own transaction would be rolled back with the job's.
        $db->rollBack(0);

        try {
            $queue = $container->make(Queue::class);
            $queue->push(new JobThatTimesOut());
            $job = $queue->pop();

            $db->beginTransaction();
            $db->table('settings')->insert(['key' => 'timed-out-job', 'value' => 'unfinished']);

            $job->fail(TimeoutExceededException::forJob($job));

            // What the kill does to a transaction that is still open.
            $db->rollBack(0);

            $this->assertEquals(0, $db->table('queue_jobs')->count(), 'It must not run again.');
            $this->assertEquals(1, $db->table('queue_failed_jobs')->count());
            $this->assertFalse($db->table('settings')->where('key', 'timed-out-job')->exists());
        } finally {
            $db->rollBack(0);
            $db->table('queue_jobs')->delete();
            $db->table('queue_failed_jobs')->delete();
            $db->beginTransaction();
        }
    }
}

class JobThatTimesOut extends AbstractJob
{
    public function handle(): void
    {
    }
}
