<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Api\Context;
use Flarum\Extend\Event;
use Flarum\Gdpr\Api\Resource\ErasureRequestResource;
use Flarum\Gdpr\Console\ProcessEraseRequests;
use Flarum\Gdpr\Data\Type;
use Flarum\Gdpr\Extend\UserData;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Event\Deleted;
use Flarum\User\Event\Deleting;
use Flarum\User\Exception\PermissionDeniedException;
use Flarum\User\User;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use RuntimeException;

/**
 * Tests erasure request behaviour when jobs wait on an async queue worker
 * (database driver) instead of executing synchronously inside the HTTP request.
 */
class QueuedErasureTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        QueuedThrowingType::$shouldFail = false;

        $this->config('queue', ['driver' => 'database']);
        $this->extension('flarum-gdpr');
        $this->extend((new UserData())->addType(QueuedThrowingType::class));

        $this->setting('mail_driver', 'log');
        $this->setting('flarum-gdpr.allow-deletion', true);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'user5', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user5@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'processErasure', 'group_id' => 4],
            ],
            'gdpr_erasure' => [
                ['id' => 1, 'user_id' => 5, 'verification_token' => 'abc123', 'status' => 'user_confirmed', 'created_at' => Carbon::now()->subDays(31), 'user_confirmed_at' => Carbon::now()->subDays(31)],
            ],
        ]);
    }

    private function runNextQueuedJob(int $maxTries = 1): void
    {
        $worker = $this->app()->getContainer()->make(Worker::class);
        $worker->runNextJob('flarum', 'default', new WorkerOptions(sleep: 0, maxTries: $maxTries));
    }

    private function approveRequest(string $mode = ErasureRequest::MODE_DELETION): ResponseInterface
    {
        return $this->send(
            $this->request('PATCH', '/api/user-erasure-requests/1', [
                'authenticatedAs' => 3,
                'json' => [
                    'data' => [
                        'attributes' => [
                            'processorComment' => 'Approved',
                            'processedMode' => $mode,
                        ],
                    ],
                ],
            ])
        );
    }

    #[Test]
    public function deletion_events_are_dispatched_once_by_the_worker(): void
    {
        $dispatched = [];

        foreach ([Deleting::class, Deleted::class] as $class) {
            $this->extend((new Event())->listen($class, function (Deleting|Deleted $event) use (&$dispatched): void {
                $dispatched[] = [$event::class, $event->user->id, $event->actor?->id];
            }));
        }

        $this->assertEquals(200, $this->approveRequest()->getStatusCode());
        $this->assertSame([], $dispatched);

        $payload = $this->database()->table('queue_jobs')->value('payload');
        $this->runNextQueuedJob();

        $expected = [[Deleting::class, 5, 3], [Deleted::class, 5, 3]];
        $this->assertSame($expected, $dispatched);

        $this->app()->getContainer()->make(Queue::class)->pushRaw($payload);
        $this->runNextQueuedJob();

        $this->assertSame(0, $this->database()->table('queue_jobs')->count());
        $this->assertSame($expected, $dispatched);
    }

    #[Test]
    public function queued_request_cannot_be_cancelled_approved_twice_or_requeued_by_scheduler()
    {
        $response = $this->approveRequest();
        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $json = json_decode((string) $response->getBody(), true);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSING, $json['data']['attributes']['status']);
        $this->assertNull($json['data']['attributes']['processedAt']);

        $db = $this->database();
        $this->assertSame(1, $db->table('queue_jobs')->count());

        // Hidden from moderator list while queued.
        $listResponse = $this->send(
            $this->request('GET', '/api/user-erasure-requests', ['authenticatedAs' => 3])
        );
        $this->assertEquals(200, $listResponse->getStatusCode());
        $this->assertCount(0, json_decode((string) $listResponse->getBody(), true)['data']);

        // Member cannot cancel while queued.
        $cancelResponse = $this->send(
            $this->request('POST', '/api/user-erasure-requests/1/cancel', ['authenticatedAs' => 5])
        );
        $this->assertEquals(403, $cancelResponse->getStatusCode());

        // Member cannot overwrite the queued request with a new create call.
        $createResponse = $this->send(
            $this->request('POST', '/api/user-erasure-requests', [
                'authenticatedAs' => 5,
                'json' => [
                    'data' => ['attributes' => []],
                    'meta' => ['password' => 'too-obscure'],
                ],
            ])
        );
        $this->assertEquals(422, $createResponse->getStatusCode());

        // Second approval is refused with 403 and does not enqueue a duplicate job.
        $secondApproval = $this->approveRequest(ErasureRequest::MODE_ANONYMIZATION);
        $this->assertEquals(403, $secondApproval->getStatusCode());
        $this->assertSame(1, $db->table('queue_jobs')->count());

        // Scheduled command skips requests already queued for processing.
        $this->app()->getContainer()->call([new ProcessEraseRequests(), 'handle']);
        $this->assertSame(1, $db->table('queue_jobs')->count());

        // Worker runs the job and completes the erasure.
        $this->runNextQueuedJob();

        $this->assertNull(User::find(5));
        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $request->status);
        $this->assertNotNull($request->processed_at);
        $this->assertSame(0, $db->table('queue_jobs')->count());
    }

    #[Test]
    public function queued_job_aborts_if_request_was_cancelled_before_execution()
    {
        $this->assertEquals(200, $this->approveRequest()->getStatusCode());
        $this->assertSame(1, $this->database()->table('queue_jobs')->count());

        // Simulate a concurrent cancellation that landed before the worker locked the row.
        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_CANCELLED,
            'cancelled_at' => Carbon::now(),
        ]);

        $this->runNextQueuedJob();

        $this->assertNotNull(User::find(5), 'Cancelled request must not erase the user.');
        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_CANCELLED, $request->status);
        $this->assertNull($request->processed_at);
    }

    #[Test]
    public function failed_queued_job_releases_request_so_it_can_be_retried()
    {
        QueuedThrowingType::$shouldFail = true;

        $this->assertEquals(200, $this->approveRequest()->getStatusCode());
        $this->assertEquals(ErasureRequest::STATUS_PROCESSING, ErasureRequest::find(1)->status);

        $this->runNextQueuedJob(maxTries: 1);

        $this->assertNotNull(User::find(5));
        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $request->status);
        $this->assertNull($request->processed_at);
        $this->assertEquals(3, $request->processed_by);
        $this->assertEquals(ErasureRequest::MODE_DELETION, $request->processed_mode);

        // Once the failing type stops throwing, a moderator can approve and the worker completes it.
        QueuedThrowingType::$shouldFail = false;

        $this->assertEquals(200, $this->approveRequest()->getStatusCode());
        $this->runNextQueuedJob(maxTries: 1);

        $this->assertNull(User::find(5));
        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $request->status);
        $this->assertNotNull($request->processed_at);
    }

    #[Test]
    public function scheduled_command_skips_queued_manual_requests_with_old_confirmation_date()
    {
        $response = $this->send(
            $this->request('DELETE', '/api/users/5', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );
        $this->assertEquals(204, $response->getStatusCode());

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_MANUAL, $request->status);
        $this->assertNull($request->processed_at);
        $this->assertSame(1, $this->database()->table('queue_jobs')->count());

        // Even though user_confirmed_at is > 30 days old, the scheduler must skip STATUS_MANUAL.
        $this->app()->getContainer()->call([new ProcessEraseRequests(), 'handle']);

        $this->assertSame(1, $this->database()->table('queue_jobs')->count());
        $this->assertNull(ErasureRequest::find(1)->processor_comment);

        $this->runNextQueuedJob();

        $this->assertNull(User::find(5));
        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_MANUAL, $request->status);
        $this->assertNotNull($request->processed_at);
    }

    #[Test]
    public function member_cannot_overwrite_queued_manual_admin_deletion()
    {
        $response = $this->send(
            $this->request('DELETE', '/api/users/5', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );
        $this->assertEquals(204, $response->getStatusCode());

        // Member tries to submit a new erasure request while the admin deletion is queued.
        $createResponse = $this->send(
            $this->request('POST', '/api/user-erasure-requests', [
                'authenticatedAs' => 5,
                'json' => [
                    'data' => ['attributes' => ['reason' => 'Trying to overwrite']],
                    'meta' => ['password' => 'too-obscure'],
                ],
            ])
        );
        $this->assertEquals(422, $createResponse->getStatusCode());

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_MANUAL, $request->status);
        $this->assertNull($request->processed_at);

        // Worker runs the queued admin deletion and erases the account.
        $this->runNextQueuedJob();

        $this->assertNull(User::find(5));
        $this->assertNotNull(ErasureRequest::find(1)->processed_at);
    }

    #[Test]
    public function failed_queued_admin_deletion_restores_members_confirmed_request_and_unblocks_new_requests()
    {
        $this->app();

        QueuedThrowingType::$shouldFail = true;

        $originalConfirmedAt = ErasureRequest::find(1)->user_confirmed_at;

        // User 5 had a confirmed request; failed admin deletion must restore it.
        $response = $this->send(
            $this->request('DELETE', '/api/users/5', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );
        $this->assertEquals(204, $response->getStatusCode());

        $this->runNextQueuedJob(maxTries: 1);

        $this->assertNotNull(User::find(5));
        $restored = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $restored->status);
        $this->assertTrue($originalConfirmedAt->equalTo($restored->user_confirmed_at));
        $this->assertNull($restored->processed_at);
        $this->assertNull($restored->processed_by);
        $this->assertNull($restored->processed_mode);
        $this->assertNull($restored->processing_started_at);
        $this->assertNull($restored->previous_state);

        // User 2 had no prior request; failed admin deletion parks the row in
        // STATUS_CANCELLED so queue retries unserialize cleanly without blocking
        // user 2 from creating a new request.
        $response2 = $this->send(
            $this->request('DELETE', '/api/users/2', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );
        $this->assertEquals(204, $response2->getStatusCode());

        // Capture the serialized payload before running so we can simulate `queue:retry`.
        $failedPayload = $this->database()->table('queue_jobs')->orderByDesc('id')->value('payload');
        $this->assertNotNull($failedPayload);

        $this->runNextQueuedJob(maxTries: 1);

        $this->assertNotNull(User::find(2));
        $cancelledRow = ErasureRequest::query()->where('user_id', 2)->first();
        $this->assertNotNull($cancelledRow);
        $this->assertEquals(ErasureRequest::STATUS_CANCELLED, $cancelledRow->status);

        // User 2 can still create a new erasure request after the failed admin deletion.
        $createResponse = $this->send(
            $this->request('POST', '/api/user-erasure-requests', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => ['attributes' => []],
                    'meta' => ['password' => 'too-obscure'],
                ],
            ])
        );
        $this->assertEquals(201, $createResponse->getStatusCode(), (string) $createResponse->getBody());

        // Retrying the old failed manual job after the member created a new request
        // must fail visibly rather than silently skipping or erasing the user.
        QueuedThrowingType::$shouldFail = false;
        $decoded = json_decode((string) $failedPayload, true);
        $retriedJob = unserialize($decoded['data']['command']);
        $container = $this->app()->getContainer();

        try {
            $container->call([$retriedJob, 'handle']);
            $this->fail('Expected retrying a superseded manual erasure job to fail visibly.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Cannot retry manual erasure request', $e->getMessage());
        }

        $this->assertNotNull(User::find(2));
        $this->assertEquals(ErasureRequest::STATUS_AWAITING_USER_CONFIRMATION, ErasureRequest::query()->where('user_id', 2)->first()->status);
    }

    #[Test]
    public function retrying_failed_manual_admin_deletion_reclaims_cancelled_row_when_unchanged()
    {
        QueuedThrowingType::$shouldFail = true;

        $response = $this->send(
            $this->request('DELETE', '/api/users/2', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );
        $this->assertEquals(204, $response->getStatusCode());

        $payload = $this->database()->table('queue_jobs')->orderByDesc('id')->value('payload');
        $this->runNextQueuedJob(maxTries: 1);

        $this->assertNotNull(User::find(2));
        $row = ErasureRequest::query()->where('user_id', 2)->first();
        $this->assertNotNull($row);
        $this->assertEquals(ErasureRequest::STATUS_CANCELLED, $row->status);

        // Simulate `queue:retry` unserializing the failed job after the transient error clears.
        QueuedThrowingType::$shouldFail = false;
        $decoded = json_decode((string) $payload, true);
        $retriedJob = unserialize($decoded['data']['command']);
        $this->app()->getContainer()->call([$retriedJob, 'handle']);

        $this->assertNull(User::find(2), 'Retrying an unchanged failed manual deletion must complete the erasure.');
        $done = $row->fresh();
        $this->assertEquals(ErasureRequest::STATUS_MANUAL, $done->status);
        $this->assertNotNull($done->processed_at);
        $this->assertNull($done->cancelled_at);
    }

    #[Test]
    public function stale_processing_and_manual_requests_are_requeued_preserving_mode_and_attempts()
    {
        $app = $this->app();

        // Older than 30 days so a naive reset-and-reclaim would overwrite deletion with default anonymization.
        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_PROCESSING,
            'user_confirmed_at' => Carbon::now()->subDays(35),
            'processed_by' => 3,
            'processed_mode' => ErasureRequest::MODE_DELETION,
            'processor_comment' => 'Moderator approved deletion',
            'auto_attempts' => 0,
            'processing_started_at' => Carbon::now()->subHour(),
        ]);

        // Fresh processing request must not be re-queued yet.
        $app->getContainer()->call([new ProcessEraseRequests(), 'handle']);
        $this->assertSame(0, $this->database()->table('queue_jobs')->count());

        // Once older than STALE_PROCESSING_HOURS, the command re-queues the same
        // request keeping its moderator mode and without burning an auto_attempt.
        ErasureRequest::query()->whereKey(1)->update([
            'processing_started_at' => Carbon::now()->subHours(ProcessEraseRequests::STALE_PROCESSING_HOURS + 1),
        ]);

        $app->getContainer()->call([new ProcessEraseRequests(), 'handle']);

        $requeued = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSING, $requeued->status);
        $this->assertEquals(3, $requeued->processed_by);
        $this->assertEquals(ErasureRequest::MODE_DELETION, $requeued->processed_mode);
        $this->assertEquals('Moderator approved deletion', $requeued->processor_comment);
        $this->assertEquals(0, $requeued->auto_attempts);
        $this->assertSame(1, $this->database()->table('queue_jobs')->count());

        // Simulate a duplicate job already waiting on a backlogged queue: running
        // both completes the deletion once and safely skips the second.
        $this->app()->getContainer()->make(Queue::class)->push(new ErasureJob($requeued));
        $this->runNextQueuedJob();
        $this->runNextQueuedJob();

        $this->assertNull(User::find(5));
        $done = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $done->status);
        $this->assertEquals(ErasureRequest::MODE_DELETION, $done->processed_mode);
        $this->assertNotNull($done->processed_at);

        // Stale queued manual deletion for user 2 is also re-queued intact.
        $manual = new ErasureRequest();
        $manual->user_id = 2;
        $manual->status = ErasureRequest::STATUS_MANUAL;
        $manual->created_at = Carbon::now()->subHours(ProcessEraseRequests::STALE_PROCESSING_HOURS + 1);
        $manual->processed_by = 1;
        $manual->processed_mode = ErasureRequest::MODE_DELETION;
        $manual->processing_started_at = Carbon::now()->subHours(ProcessEraseRequests::STALE_PROCESSING_HOURS + 1);
        $manual->save();

        $app->getContainer()->call([new ProcessEraseRequests(), 'handle']);

        $this->assertSame(1, $this->database()->table('queue_jobs')->count());
        $this->assertEquals(ErasureRequest::STATUS_MANUAL, $manual->fresh()->status);

        $this->runNextQueuedJob();
        $this->assertNull(User::find(2));
        $this->assertNotNull($manual->fresh()->processed_at);
    }

    #[Test]
    public function stale_requeues_are_capped_and_push_failure_preserves_original_state()
    {
        $app = $this->app();
        $staleAt = Carbon::now()->subHours(ProcessEraseRequests::STALE_PROCESSING_HOURS + 1)->startOfSecond();

        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_PROCESSING,
            'user_confirmed_at' => Carbon::now()->subDays(35),
            'processed_by' => 3,
            'processed_mode' => ErasureRequest::MODE_DELETION,
            'processor_comment' => 'Moderator approved deletion',
            'auto_attempts' => 0,
            'requeue_attempts' => 0,
            'processing_started_at' => $staleAt,
        ]);

        // If pushing the re-queued job fails, the request must stay intact (mode and
        // processing_started_at preserved) so the next scheduled run retries it.
        $failingQueue = Mockery::mock(Queue::class);
        $failingQueue->shouldReceive('push')->once()->andThrow(new RuntimeException('Redis unavailable'));

        $app->getContainer()->call([new ProcessEraseRequests(), 'handle'], ['queue' => $failingQueue]);

        $preserved = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSING, $preserved->status);
        $this->assertEquals(ErasureRequest::MODE_DELETION, $preserved->processed_mode);
        $this->assertEquals(3, $preserved->processed_by);
        $this->assertEquals(0, $preserved->requeue_attempts);
        $this->assertTrue($staleAt->equalTo($preserved->processing_started_at));

        // Re-queueing succeeds up to MAX_STALE_REQUEUES times, then releases the stuck
        // request on the next stale check and marks auto_attempts exhausted so it stops looping.
        for ($i = 1; $i <= ProcessEraseRequests::MAX_STALE_REQUEUES; $i++) {
            ErasureRequest::query()->whereKey(1)->update(['processing_started_at' => $staleAt]);
            $app->getContainer()->call([new ProcessEraseRequests(), 'handle']);

            $row = ErasureRequest::find(1);
            $this->assertEquals(ErasureRequest::STATUS_PROCESSING, $row->status);
            $this->assertEquals($i, $row->requeue_attempts);
            $this->assertEquals(0, $row->auto_attempts);
        }

        // Drain queued jobs without running them, then trigger one more stale check past the cap.
        $this->database()->table('queue_jobs')->delete();
        ErasureRequest::query()->whereKey(1)->update(['processing_started_at' => $staleAt]);
        $app->getContainer()->call([new ProcessEraseRequests(), 'handle']);

        $released = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $released->status);
        $this->assertEquals(0, $released->requeue_attempts);
        $this->assertGreaterThanOrEqual(ProcessEraseRequests::MAX_ATTEMPTS, $released->auto_attempts);
        $this->assertSame(0, $this->database()->table('queue_jobs')->count());
    }

    #[Test]
    public function approval_does_not_overwrite_a_concurrently_cancelled_request()
    {
        $container = $this->app()->getContainer();
        /** @var ErasureRequest $staleModel */
        $staleModel = ErasureRequest::find(1);
        $staleModel->processed_mode = ErasureRequest::MODE_DELETION;
        $staleModel->processor_comment = 'Approved';

        // Simulate a concurrent cancellation committing before the approval writes.
        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_CANCELLED,
            'cancelled_at' => Carbon::now(),
            'user_confirmed_at' => null,
        ]);

        /** @var ErasureRequestResource $resource */
        $resource = $container->make(ErasureRequestResource::class);
        /** @var Context $context */
        $context = Mockery::mock(Context::class);
        $context->shouldReceive('getActor')->andReturn(User::find(3));
        $context->shouldReceive('body')->andReturn([]);

        $this->expectException(PermissionDeniedException::class);

        try {
            $resource->update($staleModel, $context);
        } finally {
            $fresh = ErasureRequest::find(1);
            $this->assertEquals(ErasureRequest::STATUS_CANCELLED, $fresh->status);
            $this->assertNull($fresh->processing_started_at);
        }
    }

    #[Test]
    public function pre_upgrade_queued_job_with_processed_at_still_erases_user()
    {
        $container = $this->app()->getContainer();

        // Simulate a row written by the pre-upgrade code before queueing the job.
        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_PROCESSED,
            'processed_at' => Carbon::now()->subMinute(),
            'processed_by' => 3,
            'processed_mode' => ErasureRequest::MODE_DELETION,
            'processing_started_at' => null,
        ]);

        $job = new ErasureJob(ErasureRequest::find(1));
        $prop = new ReflectionProperty(ErasureJob::class, 'claimedBeforeDispatch');
        $prop->setValue($job, false);

        $container->make(Queue::class)->push($job);
        $this->runNextQueuedJob();

        $this->assertNull(User::find(5), 'Pre-upgrade queued job must still erase the user.');
        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $request->status);
        $this->assertNotNull($request->processed_at);
    }

    #[Test]
    public function pre_upgrade_queued_manual_job_with_stale_cancelled_at_still_erases_user()
    {
        $container = $this->app()->getContainer();

        // Pre-upgrade UserResourceDeleteEndpoint left cancelled_at set when overwriting a cancelled row.
        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_MANUAL,
            'cancelled_at' => Carbon::now()->subDays(2),
            'processed_at' => Carbon::now()->subMinute(),
            'processed_by' => 1,
            'processed_mode' => ErasureRequest::MODE_DELETION,
            'processing_started_at' => null,
        ]);

        $job = new ErasureJob(ErasureRequest::find(1));
        $prop = new ReflectionProperty(ErasureJob::class, 'claimedBeforeDispatch');
        $prop->setValue($job, false);

        $container->make(Queue::class)->push($job);
        $this->runNextQueuedJob();

        $this->assertNull(User::find(5), 'Pre-upgrade manual job with stale cancelled_at must still erase the user.');
    }

    #[Test]
    public function failed_on_unserialized_job_rolls_back_open_transaction_on_worker_timeout()
    {
        $this->app();
        $db = $this->database();

        // Discard TestCase's uncommitted setup rows so we can exercise rollBack(0)
        // at transaction level 0 exactly as a real queue worker does.
        $db->rollBack();

        $tempUserId = null;
        $tempRequestId = null;

        try {
            $tempUserId = $db->table('users')->insertGetId([
                'username' => 'timeout_worker_user',
                'email' => 'timeout_worker_user@machine.local',
                'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim',
                'is_email_confirmed' => 1,
                'joined_at' => Carbon::now(),
            ]);

            $tempRequestId = $db->table('gdpr_erasure')->insertGetId([
                'user_id' => $tempUserId,
                'status' => ErasureRequest::STATUS_PROCESSING,
                'created_at' => Carbon::now()->subDays(2),
                'user_confirmed_at' => Carbon::now()->subDay(),
                'processed_mode' => ErasureRequest::MODE_DELETION,
                'processing_started_at' => Carbon::now(),
                'auto_attempts' => 0,
                'requeue_attempts' => 0,
            ]);

            $unserialized = unserialize(serialize(new ErasureJob(ErasureRequest::find($tempRequestId))));

            // Simulate a worker timeout firing failed() while the job's transaction is open.
            $db->beginTransaction();
            $this->assertSame(1, $db->transactionLevel());

            $unserialized->failed(new TimeoutExceededException('Worker timed out.'));

            $this->assertSame(0, $db->transactionLevel());
            $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, ErasureRequest::find($tempRequestId)->status);
        } finally {
            if ($db->transactionLevel() > 0) {
                $db->rollBack(0);
            }
            if ($tempRequestId !== null) {
                $db->table('gdpr_erasure')->where('id', $tempRequestId)->delete();
            }
            if ($tempUserId !== null) {
                $db->table('users')->where('id', $tempUserId)->delete();
            }
            $db->beginTransaction();
        }
    }

    #[Test]
    public function skipped_erasure_jobs_log_warning_including_queue_retry_after_failure()
    {
        $container = $this->app()->getContainer();
        $records = [];

        $logger = new class($records) extends AbstractLogger {
            /** @var array<int, array{level: mixed, message: string}> */
            public array $records;

            public function __construct(array &$records)
            {
                $this->records = &$records;
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => (string) $message];
            }
        };
        $container->instance(LoggerInterface::class, $logger);

        QueuedThrowingType::$shouldFail = true;

        $this->assertEquals(200, $this->approveRequest()->getStatusCode());
        $this->runNextQueuedJob(maxTries: 1);

        // Request was released back to user_confirmed by failed().
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, ErasureRequest::find(1)->status);

        // Simulate `queue:retry` re-pushing the previously failed job after the bug is fixed.
        QueuedThrowingType::$shouldFail = false;
        $container->make(Queue::class)->push(new ErasureJob(ErasureRequest::find(1)));
        $this->runNextQueuedJob();

        $this->assertNotNull(User::find(5), 'Retried failed job must not erase a released request.');
        $this->assertNotEmpty(array_filter(
            $records,
            fn (array $entry): bool => $entry['level'] === 'warning' && str_contains($entry['message'], 'not queued for processing')
        ));
    }

    #[Test]
    public function stale_manual_request_past_requeue_cap_exhausts_auto_attempts_on_restored_member_request()
    {
        $this->setting('flarum-gdpr.default-erasure', ErasureRequest::MODE_DELETION);

        $app = $this->app();

        // Member has a >30-day-old confirmed request with auto_attempts = 0.
        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_USER_CONFIRMED,
            'user_confirmed_at' => Carbon::now()->subDays(35),
            'auto_attempts' => 0,
        ]);

        // Admin starts a manual anonymization over that request.
        $response = $this->send(
            $this->request('DELETE', '/api/users/5', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_ANONYMIZATION],
            ])
        );
        $this->assertEquals(204, $response->getStatusCode());

        // Drain the initial job and simulate the manual request exhausting its stale re-queues.
        $this->database()->table('queue_jobs')->delete();
        ErasureRequest::query()->whereKey(1)->update([
            'processing_started_at' => Carbon::now()->subHours(ProcessEraseRequests::STALE_PROCESSING_HOURS + 1),
            'requeue_attempts' => ProcessEraseRequests::MAX_STALE_REQUEUES,
        ]);

        $app->getContainer()->call([new ProcessEraseRequests(), 'handle']);

        $restored = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $restored->status);
        $this->assertGreaterThanOrEqual(ProcessEraseRequests::MAX_ATTEMPTS, $restored->auto_attempts);
        $this->assertSame(0, $this->database()->table('queue_jobs')->count(), 'Restored member request must not be picked up in the same run with default deletion mode.');
    }

    #[Test]
    public function retrying_failed_manual_deletion_of_anonymized_user_fails_visibly()
    {
        $this->app();

        // Mark user 5 as already anonymized with a completed earlier request.
        User::query()->whereKey(5)->update(['anonymized' => 1]);
        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_PROCESSED,
            'processed_mode' => ErasureRequest::MODE_ANONYMIZATION,
            'processed_at' => Carbon::now()->subDay(),
            'created_at' => Carbon::now()->subDays(2),
        ]);

        QueuedThrowingType::$shouldFail = true;

        $response = $this->send(
            $this->request('DELETE', '/api/users/5', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );
        $this->assertEquals(204, $response->getStatusCode());

        $payload = $this->database()->table('queue_jobs')->orderByDesc('id')->value('payload');
        $this->runNextQueuedJob(maxTries: 1);

        // Failure restored the earlier processed anonymization row while the user still exists.
        $restored = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $restored->status);
        $this->assertNotNull($restored->processed_at);
        $this->assertNotNull(User::find(5));

        QueuedThrowingType::$shouldFail = false;
        $decoded = json_decode((string) $payload, true);
        $retriedJob = unserialize($decoded['data']['command']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('request state has changed to "processed"');
        $this->app()->getContainer()->call([$retriedJob, 'handle']);
    }

    #[Test]
    public function second_failed_manual_admin_deletion_can_still_be_retried()
    {
        QueuedThrowingType::$shouldFail = true;
        $base = Carbon::now()->startOfSecond();

        try {
            Carbon::setTestNow($base);
            $first = $this->send(
                $this->request('DELETE', '/api/users/2', [
                    'authenticatedAs' => 1,
                    'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
                ])
            );
            $this->assertEquals(204, $first->getStatusCode());
            $this->runNextQueuedJob(maxTries: 1);

            $afterFirst = ErasureRequest::query()->where('user_id', 2)->first();
            $this->assertNotNull($afterFirst);
            $this->assertEquals(ErasureRequest::STATUS_CANCELLED, $afterFirst->status);

            // Second admin deletion at a later timestamp also fails.
            Carbon::setTestNow($base->copy()->addSeconds(10));
            $second = $this->send(
                $this->request('DELETE', '/api/users/2', [
                    'authenticatedAs' => 1,
                    'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
                ])
            );
            $this->assertEquals(204, $second->getStatusCode());

            $secondPayload = $this->database()->table('queue_jobs')->orderByDesc('id')->value('payload');
            $this->runNextQueuedJob(maxTries: 1);

            $afterSecond = $afterFirst->fresh();
            $this->assertEquals(ErasureRequest::STATUS_CANCELLED, $afterSecond->status);
            $this->assertNull($afterSecond->previous_state);

            // Retrying the second failed job should reclaim the row and delete the user.
            QueuedThrowingType::$shouldFail = false;
            $decoded = json_decode((string) $secondPayload, true);
            $retriedJob = unserialize($decoded['data']['command']);
            $this->app()->getContainer()->call([$retriedJob, 'handle']);

            $this->assertNull(User::find(2));
            $done = $afterSecond->fresh();
            $this->assertEquals(ErasureRequest::STATUS_MANUAL, $done->status);
            $this->assertNotNull($done->processed_at);
        } finally {
            Carbon::setTestNow();
        }
    }
}

class QueuedThrowingType extends Type
{
    public static bool $shouldFail = false;

    public static function dataType(): string
    {
        return 'queued-throwing';
    }

    public static function exportDescription(): string
    {
        return '';
    }

    public function export(): ?array
    {
        return null;
    }

    public static function anonymizeDescription(): string
    {
        return '';
    }

    public function anonymize(): void
    {
        if (self::$shouldFail) {
            throw new RuntimeException('Queued erasure failure.');
        }
    }

    public static function deleteDescription(): string
    {
        return '';
    }

    public function delete(): void
    {
        if (self::$shouldFail) {
            throw new RuntimeException('Queued erasure failure.');
        }
    }
}
