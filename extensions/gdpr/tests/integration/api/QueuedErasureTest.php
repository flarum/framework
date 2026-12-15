<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Gdpr\Console\ProcessEraseRequests;
use Flarum\Gdpr\Data\Type;
use Flarum\Gdpr\Extend\UserData;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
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
        $this->assertNull($request->processed_by);
        $this->assertNull($request->processed_mode);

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
