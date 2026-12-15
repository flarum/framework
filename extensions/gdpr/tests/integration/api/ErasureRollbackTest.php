<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\api;

use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Gdpr\Console\ProcessEraseRequests;
use Flarum\Gdpr\Data\Type;
use Flarum\Gdpr\DataProcessor;
use Flarum\Gdpr\Events\Erased;
use Flarum\Gdpr\Extend\UserData;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\AvatarUploader;
use Flarum\User\User;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use RuntimeException;

/**
 * A data type that fails must not leave the user half-erased, and the
 * request must stay open so it can be processed again.
 */
class ErasureRollbackTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        SelectiveThrowingType::$failingUserIds = [5];
        SelectiveThrowingType::$calls = 0;

        $this->extension('flarum-gdpr');

        $this->extend((new UserData())->addType(SelectiveThrowingType::class));

        $this->setting('mail_driver', 'log');
        $this->setting('flarum-gdpr.allow-deletion', true);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'user5', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user5@machine.local', 'is_email_confirmed' => 1, 'avatar_url' => 'rollback-avatar.png'],
                ['id' => 6, 'username' => 'user6', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user6@machine.local', 'is_email_confirmed' => 1],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => 4],
            ],
            'group_permission' => [
                ['permission' => 'processErasure', 'group_id' => 4],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Their discussion', 'user_id' => 5, 'first_post_id' => 1, 'last_post_id' => 1, 'last_post_number' => 1, 'comment_count' => 1, 'participant_count' => 1, 'created_at' => Carbon::now()],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 5, 'type' => 'comment', 'content' => '<t><p>Hello</p></t>', 'created_at' => Carbon::now()],
            ],
            'gdpr_erasure' => [
                ['id' => 1, 'user_id' => 5, 'verification_token' => 'abc123', 'status' => 'user_confirmed', 'created_at' => Carbon::now(), 'user_confirmed_at' => Carbon::now()],
                ['id' => 2, 'user_id' => 6, 'verification_token' => 'def456', 'status' => 'user_confirmed', 'created_at' => Carbon::now(), 'user_confirmed_at' => Carbon::now()],
            ],
        ]);
    }

    public function tearDown(): void
    {
        $disk = $this->app()->getContainer()->make(Factory::class)->disk('flarum-avatars');
        if ($disk->exists('rollback-avatar.png')) {
            $disk->delete('rollback-avatar.png');
        }

        parent::tearDown();
    }

    protected function process(int $id = 1, string $mode = ErasureRequest::MODE_DELETION): ResponseInterface
    {
        return $this->send(
            $this->request('PATCH', "/api/user-erasure-requests/$id", [
                'authenticatedAs' => 3,
                'json' => [
                    'data' => [
                        'attributes' => [
                            'processorComment' => 'Processed',
                            'processedMode' => $mode,
                        ],
                    ],
                ],
            ])
        );
    }

    #[Test]
    public function a_failing_data_type_rolls_back_the_erasure_and_preserves_avatar_and_request_state()
    {
        $disk = $this->app()->getContainer()->make(Factory::class)->disk('flarum-avatars');
        $disk->put('rollback-avatar.png', 'avatar-bytes');

        $response = $this->process();

        $this->assertEquals(500, $response->getStatusCode());

        // Nothing the earlier data types did survives, including the avatar file in deletion mode.
        $this->assertNotNull(User::find(5));
        $this->assertNotNull(Post::find(1));
        $this->assertNotNull(Discussion::find(1));
        $this->assertTrue($disk->exists('rollback-avatar.png'), 'Avatar file must survive a rolled-back deletion.');

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $request->status);
        $this->assertNull($request->processed_at);
        $this->assertNull($request->processed_by);
        $this->assertNull($request->processed_mode);
        $this->assertNull($request->processor_comment);
    }

    #[Test]
    public function a_failed_request_can_be_processed_again()
    {
        $disk = $this->app()->getContainer()->make(Factory::class)->disk('flarum-avatars');
        $disk->put('rollback-avatar.png', 'avatar-bytes');

        Notification::setSubjectModel('postLiked', Post::class);
        $this->database()->table('notifications')->insert([
            ['id' => 101, 'user_id' => 3, 'from_user_id' => 5, 'type' => 'postLiked', 'subject_id' => 1, 'created_at' => Carbon::now(), 'is_deleted' => 0],
            ['id' => 102, 'user_id' => 3, 'from_user_id' => 2, 'type' => 'postLiked', 'subject_id' => 999, 'created_at' => Carbon::now(), 'is_deleted' => 0],
        ]);

        $this->assertEquals(500, $this->process()->getStatusCode());
        $this->assertTrue($disk->exists('rollback-avatar.png'));
        $this->assertNotNull(Notification::find(101), 'Post notification must survive a rolled-back deletion.');

        DataProcessor::removeType(SelectiveThrowingType::class);

        $response = $this->process();

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        $this->assertNull(User::find(5));
        $this->assertFalse($disk->exists('rollback-avatar.png'), 'Avatar file must be deleted once erasure commits.');
        $this->assertNull(Notification::find(101), 'Post notification must be deleted when erasure commits.');
        $this->assertNotNull(Notification::find(102), 'Unrelated notifications must remain untouched.');

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $request->status);
        $this->assertNotNull($request->processed_at);
    }

    #[Test]
    public function failed_manual_erasure_restores_prior_request_and_succeeds_on_retry()
    {
        $this->app();

        $oldProcessedAt = Carbon::now()->subDay()->startOfSecond();
        $oldCancelledAt = Carbon::now()->subDays(2)->startOfSecond();

        // First, pre-populate an old processed row on user 5's request to verify
        // a failed admin deletion restores it and a later retry clears and succeeds.
        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_PROCESSED,
            'processed_at' => $oldProcessedAt,
            'cancelled_at' => $oldCancelledAt,
            'processor_comment' => 'Old comment',
        ]);

        $failedResponse = $this->send(
            $this->request('DELETE', '/api/users/5', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );

        $this->assertEquals(500, $failedResponse->getStatusCode());
        $this->assertNotNull(User::find(5));

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $request->status);
        $this->assertTrue($oldProcessedAt->equalTo($request->processed_at));
        $this->assertTrue($oldCancelledAt->equalTo($request->cancelled_at));
        $this->assertEquals('Old comment', $request->processor_comment);
        $this->assertNull($request->processing_started_at);
        $this->assertNull($request->previous_state);

        DataProcessor::removeType(SelectiveThrowingType::class);

        $okResponse = $this->send(
            $this->request('DELETE', '/api/users/5', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );

        $this->assertEquals(204, $okResponse->getStatusCode(), (string) $okResponse->getBody());
        $this->assertNull(User::find(5));

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_MANUAL, $request->status);
        $this->assertNotNull($request->processed_at);
        $this->assertNull($request->cancelled_at);
        $this->assertNull($request->processor_comment);
        $this->assertNull($request->processing_started_at);
        $this->assertNull($request->previous_state);
    }

    #[Test]
    public function failed_manual_erasure_restores_members_confirmed_request_and_keeps_it_visible()
    {
        $this->app();

        $confirmedAt = Carbon::now()->subDays(5)->startOfSecond();
        ErasureRequest::query()->whereKey(1)->update([
            'reason' => 'Please erase my data',
            'user_confirmed_at' => $confirmedAt,
            'auto_attempts' => 1,
        ]);

        $failedResponse = $this->send(
            $this->request('DELETE', '/api/users/5', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );

        $this->assertEquals(500, $failedResponse->getStatusCode());
        $this->assertNotNull(User::find(5));

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $request->status);
        $this->assertEquals('Please erase my data', $request->reason);
        $this->assertTrue($confirmedAt->equalTo($request->user_confirmed_at));
        $this->assertEquals(1, $request->auto_attempts);
        $this->assertNull($request->processed_at);
        $this->assertNull($request->processed_by);
        $this->assertNull($request->processed_mode);
        $this->assertNull($request->processing_started_at);
        $this->assertNull($request->previous_state);

        // Moderators can still see the member's confirmed request in the queue.
        $listResponse = $this->send(
            $this->request('GET', '/api/user-erasure-requests', ['authenticatedAs' => 3])
        );
        $this->assertEquals(200, $listResponse->getStatusCode());
        $ids = array_column(json_decode((string) $listResponse->getBody(), true)['data'], 'id');
        $this->assertContains('1', $ids);
    }

    #[Test]
    public function failed_manual_erasure_without_prior_request_cancels_row_so_member_can_request()
    {
        SelectiveThrowingType::$failingUserIds = [2];

        $failedResponse = $this->send(
            $this->request('DELETE', '/api/users/2', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );

        $this->assertEquals(500, $failedResponse->getStatusCode());
        $this->assertNotNull(User::find(2));

        $row = ErasureRequest::query()->where('user_id', 2)->first();
        $this->assertNotNull($row, 'Row must be retained in cancelled state so failed jobs can still be retried without 404.');
        $this->assertEquals(ErasureRequest::STATUS_CANCELLED, $row->status);
        $this->assertNotNull($row->cancelled_at);
        $this->assertNull($row->processed_at);
        $this->assertNull($row->processing_started_at);

        // Member is not blocked from creating their own erasure request after a failed admin deletion.
        $createResponse = $this->send(
            $this->request('POST', '/api/user-erasure-requests', [
                'authenticatedAs' => 2,
                'json' => [
                    'data' => ['attributes' => ['reason' => 'My own request']],
                    'meta' => ['password' => 'too-obscure'],
                ],
            ])
        );

        $this->assertEquals(201, $createResponse->getStatusCode(), (string) $createResponse->getBody());
    }

    #[Test]
    public function failed_manual_erasure_preserves_long_multibyte_reason_and_unreadable_snapshot()
    {
        $this->app();

        $longReason = str_repeat('а', 12000);
        ErasureRequest::query()->whereKey(1)->update([
            'reason' => $longReason,
        ]);

        $failedResponse = $this->send(
            $this->request('DELETE', '/api/users/5', [
                'authenticatedAs' => 1,
                'json' => ['gdprMode' => ErasureRequest::MODE_DELETION],
            ])
        );

        $this->assertEquals(500, $failedResponse->getStatusCode());

        $restored = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $restored->status);
        $this->assertSame($longReason, $restored->reason);

        // An unreadable raw snapshot must never be treated as "no earlier request".
        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_MANUAL,
            'processed_at' => null,
            'processing_started_at' => Carbon::now(),
            'previous_state' => '{"status":"user_confirmed","truncated',
        ]);

        $corrupted = ErasureRequest::find(1);
        $this->assertTrue($corrupted->releaseProcessing());
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, ErasureRequest::find(1)->status);
        $this->assertSame($longReason, ErasureRequest::find(1)->reason);
    }

    #[Test]
    public function migration_clears_stale_processed_at_on_open_requests()
    {
        $this->app();

        $staleProcessedAt = Carbon::now()->subDay()->startOfSecond();
        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_USER_CONFIRMED,
            'processed_at' => $staleProcessedAt,
        ]);
        ErasureRequest::query()->whereKey(2)->update([
            'status' => ErasureRequest::STATUS_PROCESSED,
            'processed_at' => $staleProcessedAt,
        ]);

        $migration = require __DIR__.'/../../../migrations/2026_12_15_000000_add_auto_attempts_to_gdpr_erasure_table.php';
        $migration['up']($this->database()->getSchemaBuilder());

        $this->assertNull(ErasureRequest::find(1)->processed_at);
        $this->assertTrue($staleProcessedAt->equalTo(ErasureRequest::find(2)->processed_at));
    }

    #[Test]
    public function scheduled_command_continues_past_a_failing_request_resets_mode_and_caps_retries()
    {
        $app = $this->app();

        $oldDate = Carbon::now()->subDays(31);
        ErasureRequest::query()->whereKey(1)->update([
            'user_confirmed_at' => $oldDate,
            // Stale fields from a hypothetical earlier admin deletion attempt.
            'processed_by' => 3,
            'processed_mode' => ErasureRequest::MODE_DELETION,
        ]);
        ErasureRequest::query()->whereKey(2)->update([
            'user_confirmed_at' => $oldDate,
        ]);

        // Run 1: request #1 fails, but request #2 still succeeds in the same run.
        $app->getContainer()->call([new ProcessEraseRequests(), 'handle']);

        $failed = ErasureRequest::find(1);
        $succeeded = ErasureRequest::find(2);

        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $failed->status);
        $this->assertNull($failed->processed_at);
        $this->assertNull($failed->processed_by);
        $this->assertNull($failed->processed_mode);
        $this->assertEquals(1, $failed->auto_attempts);
        $this->assertNotNull(User::find(5));

        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $succeeded->status);
        $this->assertNotNull($succeeded->processed_at);
        $this->assertEquals(ErasureRequest::MODE_ANONYMIZATION, $succeeded->processed_mode);
        $this->assertNull($succeeded->processed_by);

        // Runs 2 and 3 reach MAX_ATTEMPTS; Run 4 must stop retrying request #1.
        $app->getContainer()->call([new ProcessEraseRequests(), 'handle']);
        $app->getContainer()->call([new ProcessEraseRequests(), 'handle']);
        $this->assertEquals(ProcessEraseRequests::MAX_ATTEMPTS, ErasureRequest::find(1)->auto_attempts);
        $this->assertEquals(ProcessEraseRequests::MAX_ATTEMPTS, SelectiveThrowingType::$calls);

        $app->getContainer()->call([new ProcessEraseRequests(), 'handle']);
        $this->assertEquals(ProcessEraseRequests::MAX_ATTEMPTS, ErasureRequest::find(1)->auto_attempts);
        $this->assertEquals(ProcessEraseRequests::MAX_ATTEMPTS, SelectiveThrowingType::$calls);

        // The API exposes autoAttempts so the moderator modal knows auto-processing stopped.
        $listResponse = $this->send(
            $this->request('GET', '/api/user-erasure-requests', ['authenticatedAs' => 3])
        );
        $this->assertEquals(200, $listResponse->getStatusCode());
        $data = json_decode((string) $listResponse->getBody(), true)['data'];
        $this->assertCount(1, $data);
        $this->assertSame(ProcessEraseRequests::MAX_ATTEMPTS, $data[0]['attributes']['autoAttempts']);
    }

    #[Test]
    public function post_commit_avatar_disk_failure_still_dispatches_erased_event()
    {
        SelectiveThrowingType::$failingUserIds = [];

        $container = $this->app()->getContainer();

        $uploader = new class($container->make(Factory::class), $container->make(ConnectionInterface::class), $container->make(LoggerInterface::class)) extends AvatarUploader {
            protected function deleteAllVariantsNow(string $basePath): bool
            {
                throw new RuntimeException('Avatar disk unavailable.');
            }
        };
        $container->instance(AvatarUploader::class, $uploader);

        $erasedDispatched = false;
        $container->make('events')->listen(Erased::class, function () use (&$erasedDispatched) {
            $erasedDispatched = true;
        });

        $response = $this->process(1, ErasureRequest::MODE_ANONYMIZATION);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue($erasedDispatched, 'Erased event must still fire when post-commit avatar cleanup throws.');
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, ErasureRequest::find(1)->status);
    }

    #[Test]
    public function completion_email_failure_still_dispatches_erased_logs_error_and_returns_success()
    {
        SelectiveThrowingType::$failingUserIds = [];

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

        $failingMailer = new class implements Mailer {
            public function to($users)
            {
                return null;
            }

            public function cc($users)
            {
                return null;
            }

            public function bcc($users)
            {
                return null;
            }

            public function raw($text, $callback)
            {
                throw new RuntimeException('SMTP connection refused.');
            }

            public function send($view, array $data = [], $callback = null)
            {
                throw new RuntimeException('SMTP connection refused.');
            }

            public function sendNow($mailable, array $data = [], $callback = null)
            {
                throw new RuntimeException('SMTP connection refused.');
            }

            public function failures()
            {
                return [];
            }
        };
        $container->instance(Mailer::class, $failingMailer);
        $container->instance('mailer', $failingMailer);

        $erasedDispatched = false;
        $container->make('events')->listen(Erased::class, function () use (&$erasedDispatched) {
            $erasedDispatched = true;
        });

        $response = $this->process(1, ErasureRequest::MODE_ANONYMIZATION);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue($erasedDispatched, 'Erased event must still fire when sending the confirmation email fails.');
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, ErasureRequest::find(1)->status);
        $this->assertNotEmpty(array_filter(
            $records,
            fn (array $entry) => $entry['level'] === 'error' && str_contains($entry['message'], 'SMTP connection refused.')
        ));
    }

    #[Test]
    public function erased_listener_failure_still_sends_confirmation_email_and_does_not_reopen_pre_upgrade_erasure()
    {
        SelectiveThrowingType::$failingUserIds = [];

        $container = $this->app()->getContainer();

        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_PROCESSED,
            'processed_at' => Carbon::now()->subMinute(),
            'processed_by' => 3,
            'processed_mode' => ErasureRequest::MODE_ANONYMIZATION,
        ]);

        $sentCount = 0;
        $spyMailer = new class($sentCount) implements Mailer {
            public int $sentCount;

            public function __construct(int &$sentCount)
            {
                $this->sentCount = &$sentCount;
            }

            public function to($users)
            {
                return null;
            }

            public function cc($users)
            {
                return null;
            }

            public function bcc($users)
            {
                return null;
            }

            public function raw($text, $callback)
            {
                $this->sentCount++;
            }

            public function send($view, array $data = [], $callback = null)
            {
                $this->sentCount++;
            }

            public function sendNow($mailable, array $data = [], $callback = null)
            {
                $this->sentCount++;
            }

            public function failures()
            {
                return [];
            }
        };
        $container->instance(Mailer::class, $spyMailer);
        $container->instance('mailer', $spyMailer);

        $container->make('events')->listen(Erased::class, function () {
            throw new RuntimeException('Audit listener failed.');
        });

        $job = new ErasureJob(ErasureRequest::find(1));
        $prop = new ReflectionProperty(ErasureJob::class, 'claimedBeforeDispatch');
        $prop->setValue($job, false);

        try {
            $container->call([$job, 'handle']);
            $this->fail('Expected Erased listener exception to propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('Audit listener failed.', $e->getMessage());
            $job->failed($e);
        }

        $this->assertSame(1, $sentCount, 'Confirmation email must still be sent when an Erased listener throws.');

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $request->status, 'Committed pre-upgrade erasure must not be reopened when a post-commit listener fails.');
        $this->assertNotNull($request->processed_at);
    }
}

class SelectiveThrowingType extends Type
{
    /** @var int[] */
    public static array $failingUserIds = [5];

    public static int $calls = 0;

    public static function dataType(): string
    {
        return 'throwing';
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
        if (in_array($this->user->id, self::$failingUserIds, true)) {
            self::$calls++;

            throw new RuntimeException('This data type always fails for this user.');
        }
    }

    public static function deleteDescription(): string
    {
        return '';
    }

    public function delete(): void
    {
        if (in_array($this->user->id, self::$failingUserIds, true)) {
            self::$calls++;

            throw new RuntimeException('This data type always fails for this user.');
        }
    }
}
