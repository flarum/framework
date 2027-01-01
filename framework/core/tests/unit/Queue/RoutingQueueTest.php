<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Queue;

use Flarum\Queue\AbstractJob;
use Flarum\Queue\RoutingQueue;
use Flarum\Testing\unit\TestCase;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Queue\NullQueue;
use Illuminate\Queue\QueueRoutes;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class RoutingQueueTest extends TestCase
{
    private function recordingQueue(): Queue
    {
        return new class() implements Queue {
            /** @var array<int, array{method: string, job: mixed, queue: mixed}> */
            public array $pushed = [];

            /** @var array<int, array<int, mixed>> */
            public array $popped = [];

            public function push($job, $data = '', $queue = null)
            {
                $this->pushed[] = ['method' => 'push', 'job' => $job, 'queue' => $queue];

                return null;
            }

            public function later($delay, $job, $data = '', $queue = null)
            {
                $this->pushed[] = ['method' => 'later', 'job' => $job, 'queue' => $queue];

                return null;
            }

            public function bulk($jobs, $data = '', $queue = null)
            {
                foreach ((array) $jobs as $job) {
                    $this->pushed[] = ['method' => 'bulk', 'job' => $job, 'queue' => $queue];
                }

                return null;
            }

            public function pushOn($queue, $job, $data = '')
            {
                return $this->push($job, $data, $queue);
            }

            public function laterOn($queue, $delay, $job, $data = '')
            {
                return $this->later($delay, $job, $data, $queue);
            }

            public function pushRaw($payload, $queue = null, array $options = [])
            {
                return null;
            }

            public function pop($queue = null, $index = 0)
            {
                $this->popped[] = [$queue, $index];

                return null;
            }

            public function size($queue = null)
            {
                return 0;
            }

            public function pendingSize($queue = null)
            {
                return 0;
            }

            public function delayedSize($queue = null)
            {
                return 0;
            }

            public function reservedSize($queue = null)
            {
                return 0;
            }

            public function creationTimeOfOldestPendingJob($queue = null)
            {
                return null;
            }

            public function getConnectionName()
            {
                return 'test';
            }

            public function setConnectionName($name)
            {
                return $this;
            }
        };
    }

    /**
     * @param array<class-string, string> $routes
     */
    private function routing(Queue $inner, array $routes, ?DatabaseTransactionsManager $transactions = null): RoutingQueue
    {
        $manager = new QueueRoutes();

        foreach ($routes as $class => $queue) {
            $manager->set($class, $queue);
        }

        return new RoutingQueue($inner, $manager, $transactions);
    }

    #[Test]
    public function routes_a_registered_job_class_when_no_queue_is_given(): void
    {
        $inner = $this->recordingQueue();
        $queue = $this->routing($inner, [RoutingQueueTestJobA::class => 'gdpr']);

        $queue->push(new RoutingQueueTestJobA());

        $this->assertSame('gdpr', $inner->pushed[0]['queue']);
    }

    #[Test]
    public function an_explicit_queue_always_wins(): void
    {
        $inner = $this->recordingQueue();
        $queue = $this->routing($inner, [RoutingQueueTestJobA::class => 'gdpr']);

        $queue->push(new RoutingQueueTestJobA(), '', 'explicit');

        $this->assertSame('explicit', $inner->pushed[0]['queue']);
    }

    #[Test]
    public function an_unregistered_job_passes_through_with_null_queue(): void
    {
        $inner = $this->recordingQueue();
        $queue = $this->routing($inner, [RoutingQueueTestJobA::class => 'gdpr']);

        $queue->push(new RoutingQueueTestJobB());

        $this->assertNull($inner->pushed[0]['queue']);
    }

    #[Test]
    public function sibling_job_classes_route_independently(): void
    {
        $inner = $this->recordingQueue();
        $queue = $this->routing($inner, [
            RoutingQueueTestJobA::class => 'realtime',
            RoutingQueueTestJobB::class => 'gdpr',
        ]);

        $queue->push(new RoutingQueueTestJobA());
        $queue->push(new RoutingQueueTestJobB());

        $this->assertSame('realtime', $inner->pushed[0]['queue']);
        $this->assertSame('gdpr', $inner->pushed[1]['queue']);
    }

    #[Test]
    public function later_is_routed_too(): void
    {
        $inner = $this->recordingQueue();
        $queue = $this->routing($inner, [RoutingQueueTestJobA::class => 'gdpr']);

        $queue->later(60, new RoutingQueueTestJobA());

        $this->assertSame('gdpr', $inner->pushed[0]['queue']);
    }

    #[Test]
    public function a_string_job_name_is_passed_through_untouched(): void
    {
        // Jobs pushed by class-string name (not an object) can't be routed by
        // instance; they must pass through rather than error.
        $inner = $this->recordingQueue();
        $queue = $this->routing($inner, [RoutingQueueTestJobA::class => 'gdpr']);

        $queue->push('some-string-job');

        $this->assertNull($inner->pushed[0]['queue']);
    }

    #[Test]
    public function non_routing_methods_delegate(): void
    {
        $inner = $this->recordingQueue();
        $queue = $this->routing($inner, []);

        $this->assertSame('test', $queue->getConnectionName());
        $this->assertSame(0, $queue->size());
    }

    #[Test]
    public function pop_forwards_the_queue_index_to_the_driver(): void
    {
        $inner = $this->recordingQueue();
        $queue = $this->routing($inner, []);

        $queue->pop('default', 1);

        $this->assertSame([['default', 1]], $inner->popped);
    }

    #[Test]
    public function a_route_on_an_abstract_base_covers_its_subclasses(): void
    {
        $inner = $this->recordingQueue();
        // Route the abstract base; both concrete subclasses inherit it.
        $queue = $this->routing($inner, [RoutingQueueTestBase::class => 'gdpr']);

        $queue->push(new RoutingQueueTestChildA());
        $queue->push(new RoutingQueueTestChildB());

        $this->assertSame('gdpr', $inner->pushed[0]['queue']);
        $this->assertSame('gdpr', $inner->pushed[1]['queue']);
    }

    #[Test]
    public function the_most_specific_route_wins(): void
    {
        $inner = $this->recordingQueue();
        $queue = $this->routing($inner, [
            RoutingQueueTestBase::class => 'gdpr',
            RoutingQueueTestChildA::class => 'exports',
        ]);

        // Child A has its own route; Child B falls back to the base's.
        $queue->push(new RoutingQueueTestChildA());
        $queue->push(new RoutingQueueTestChildB());

        $this->assertSame('exports', $inner->pushed[0]['queue']);
        $this->assertSame('gdpr', $inner->pushed[1]['queue']);
    }

    /**
     * @return array<string, array{\Closure(RoutingQueue, AbstractJob): mixed}>
     */
    public static function waysToPush(): array
    {
        return [
            'push' => [fn (RoutingQueue $queue, AbstractJob $job) => $queue->push($job)],
            'later' => [fn (RoutingQueue $queue, AbstractJob $job) => $queue->later(60, $job)],
            'bulk' => [fn (RoutingQueue $queue, AbstractJob $job) => $queue->bulk([$job])],
            'pushOn' => [fn (RoutingQueue $queue, AbstractJob $job) => $queue->pushOn('mail', $job)],
            'laterOn' => [fn (RoutingQueue $queue, AbstractJob $job) => $queue->laterOn('mail', 60, $job)],
        ];
    }

    private function storingQueue(DatabaseTransactionsManager $transactions): RoutingQueueTestStore
    {
        $container = new Container();
        $container->instance('db.transactions', $transactions);

        $store = new RoutingQueueTestStore();
        $store->setContainer($container);

        return $store;
    }

    #[Test]
    #[DataProvider('waysToPush')]
    public function a_job_pushed_in_a_transaction_is_stored_once_it_commits(\Closure $push): void
    {
        $transactions = new DatabaseTransactionsManager();
        $store = $this->storingQueue($transactions);

        $transactions->begin('flarum', 1);
        $push($this->routing($store, [], $transactions), new RoutingQueueTestJobA());

        $this->assertSame(0, $store->stored, 'A worker could run the job before its data is committed.');

        $transactions->commit('flarum', 1, 0);

        $this->assertSame(1, $store->stored);
    }

    #[Test]
    public function a_job_pushed_in_a_transaction_is_dropped_when_it_rolls_back(): void
    {
        $transactions = new DatabaseTransactionsManager();
        $store = $this->storingQueue($transactions);

        $transactions->begin('flarum', 1);
        $this->routing($store, [], $transactions)->push(new RoutingQueueTestJobA());
        $transactions->rollback('flarum', 0);

        $this->assertSame(0, $store->stored);
    }

    #[Test]
    #[DataProvider('waysToPush')]
    public function a_job_pushed_outside_a_transaction_is_stored_at_once(\Closure $push): void
    {
        $transactions = new DatabaseTransactionsManager();
        $store = $this->storingQueue($transactions);

        $push($this->routing($store, [], $transactions), new RoutingQueueTestJobA());

        $this->assertSame(1, $store->stored);
    }

    #[Test]
    public function a_push_outside_a_transaction_returns_the_job_id(): void
    {
        $transactions = new DatabaseTransactionsManager();
        $queue = $this->routing($this->storingQueue($transactions), [], $transactions);

        $this->assertSame(1, $queue->push(new RoutingQueueTestJobA()));
    }

    #[Test]
    public function a_job_can_opt_out_of_waiting_for_the_commit(): void
    {
        $transactions = new DatabaseTransactionsManager();
        $store = $this->storingQueue($transactions);

        $transactions->begin('flarum', 1);
        $this->routing($store, [], $transactions)->push((new RoutingQueueTestJobA())->beforeCommit());

        $this->assertSame(1, $store->stored);
    }

    #[Test]
    public function the_database_queue_stores_a_job_in_the_same_transaction(): void
    {
        $transactions = new DatabaseTransactionsManager();
        $transactions->begin('flarum', 1);

        $job = new RoutingQueueTestJobA();
        $driver = m::mock(DatabaseQueue::class, [m::mock(Connection::class), 'queue_jobs']);
        $driver->shouldReceive('push')->once()->with($job, '', null);

        $this->routing($driver, [], $transactions)->push($job);

        $this->assertNull($job->afterCommit);
    }
}

/**
 * A driver whose jobs are visible to a worker the moment they are stored, as with Redis.
 */
class RoutingQueueTestStore extends NullQueue
{
    public int $stored = 0;

    public function push($job, $data = '', $queue = null)
    {
        return $this->enqueueUsing($job, '{}', $queue, null, fn () => ++$this->stored);
    }

    public function later($delay, $job, $data = '', $queue = null)
    {
        return $this->enqueueUsing($job, '{}', $queue, $delay, fn () => ++$this->stored);
    }
}

class RoutingQueueTestJobA extends AbstractJob
{
}

class RoutingQueueTestJobB extends AbstractJob
{
}

abstract class RoutingQueueTestBase extends AbstractJob
{
}

class RoutingQueueTestChildA extends RoutingQueueTestBase
{
}

class RoutingQueueTestChildB extends RoutingQueueTestBase
{
}
