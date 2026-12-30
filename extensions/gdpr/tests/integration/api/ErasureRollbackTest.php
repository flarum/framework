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
use Flarum\Gdpr\Events\Erasing;
use Flarum\Gdpr\Extend\UserData;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Http\AccessToken;
use Flarum\Http\DeveloperAccessToken;
use Flarum\Http\SessionAccessToken;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\AvatarUploader;
use Flarum\User\User;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\ConnectionInterface;
use PDO;
use PDOException;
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

        $this->database()->table('gdpr_exports')->insert([
            'id' => 1, 'user_id' => 5, 'actor_id' => 5, 'created_at' => Carbon::now(), 'destroys_at' => Carbon::now(), 'downloaded_at' => Carbon::now(), 'downloaded_ip' => '1.2.3.4',
        ]);

        $response = $this->process();

        $this->assertEquals(500, $response->getStatusCode());

        // Nothing the earlier data types did survives, including the avatar file in deletion mode.
        $this->assertNotNull(User::find(5));
        $this->assertNotNull(Post::find(1));
        $this->assertNotNull(Discussion::find(1));
        $this->assertTrue($disk->exists('rollback-avatar.png'), 'Avatar file must survive a rolled-back deletion.');
        $this->assertEquals('1.2.3.4', $this->database()->table('gdpr_exports')->where('id', 1)->value('downloaded_ip'));

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $request->status);
        $this->assertNull($request->processed_at);
        $this->assertEquals(3, $request->processed_by);
        $this->assertEquals(ErasureRequest::MODE_DELETION, $request->processed_mode);
        $this->assertEquals('Processed', $request->processor_comment);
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
    public function scheduled_command_continues_past_a_failing_request_and_caps_retries()
    {
        $app = $this->app();

        $oldDate = Carbon::now()->subDays(31);
        ErasureRequest::query()->whereKey(1)->update([
            'user_confirmed_at' => $oldDate,
            // Left over from an earlier version.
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
        $container->make('events')->listen(Erased::class, function () use (&$erasedDispatched): void {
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
        $container->make('events')->listen(Erased::class, function () use (&$erasedDispatched): void {
            $erasedDispatched = true;
        });

        $response = $this->process(1, ErasureRequest::MODE_ANONYMIZATION);

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue($erasedDispatched, 'Erased event must still fire when sending the confirmation email fails.');
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, ErasureRequest::find(1)->status);
        $this->assertNotEmpty(array_filter(
            $records,
            fn (array $entry): bool => $entry['level'] === 'error' && str_contains($entry['message'], 'SMTP connection refused.')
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

        $container->make('events')->listen(Erased::class, function (): never {
            throw new RuntimeException('Audit listener failed.');
        });

        $job = new ErasureJob(ErasureRequest::find(1));
        $prop = new ReflectionProperty(ErasureJob::class, 'claimedBeforeDispatch');
        $prop->setValue($job, false);

        // Run through a serialized job copy as a real worker does.
        $serialized = serialize($job);
        $workerJob = unserialize($serialized);
        $container->call([$workerJob, 'handle']);

        $this->assertSame(1, $sentCount, 'Confirmation email must still be sent when an Erased listener throws.');
        $this->assertNotEmpty(array_filter(
            $records,
            fn (array $entry): bool => $entry['level'] === 'error' && str_contains($entry['message'], 'Audit listener failed.')
        ));

        // Even if failed() were invoked on a fresh unserialized copy after commit,
        // the already-completed pre-upgrade erasure must not be reopened.
        unserialize($serialized)->failed(new RuntimeException('Post-commit failure.'));

        $request = ErasureRequest::find(1);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $request->status, 'Committed pre-upgrade erasure must not be reopened when a post-commit listener fails.');
        $this->assertNotNull($request->processed_at);
    }

    #[Test]
    public function the_member_is_logged_out_before_they_are_anonymized()
    {
        SelectiveThrowingType::$failingUserIds = [];

        $this->assertSame(0, $this->tokensLeftWhenErasing(ErasureRequest::STATUS_PROCESSING));
    }

    #[Test]
    public function a_skipped_anonymization_does_not_log_the_member_out()
    {
        $this->assertNull($this->tokensLeftWhenErasing(ErasureRequest::STATUS_CANCELLED));
        $this->assertSame(1, AccessToken::query()->where('user_id', 5)->count());
    }

    #[Test]
    public function a_failed_anonymization_keeps_the_members_developer_tokens()
    {
        $this->app();
        DeveloperAccessToken::generate(5);

        $this->assertEquals(500, $this->process(mode: ErasureRequest::MODE_ANONYMIZATION)->getStatusCode());

        $this->assertEquals([DeveloperAccessToken::$type], AccessToken::query()->where('user_id', 5)->pluck('type')->all());
    }

    private function tokensLeftWhenErasing(string $status): ?int
    {
        $container = $this->app()->getContainer();

        AccessToken::query()->where('user_id', 5)->delete();
        SessionAccessToken::generate(5);
        $request = ErasureRequest::findOrFail(1);
        $request->forceFill(['status' => $status, 'processed_mode' => ErasureRequest::MODE_ANONYMIZATION])->save();

        $tokens = null;
        $container->make('events')->listen(Erasing::class, function () use (&$tokens): void {
            $tokens = AccessToken::query()->where('user_id', 5)->count();
        });

        $container->call([new ErasureJob($request), 'handle']);

        return $tokens;
    }

    #[Test]
    public function erasure_deletion_preserves_concurrent_reply_committed_during_transaction()
    {
        SelectiveThrowingType::$failingUserIds = [];

        $container = $this->app()->getContainer();
        $db = $this->database();

        if (! in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Requires MySQL or MariaDB to test READ COMMITTED visibility across two connections.');
        }

        // Discard TestCase's outer transaction so ErasureJob runs at transaction
        // level 0 and executes SET TRANSACTION ISOLATION LEVEL READ COMMITTED.
        $db->rollBack();

        $erasedUserId = null;
        $replierUserId = null;
        $discussionId = null;
        $requestId = null;

        try {
            $now = Carbon::now();
            $erasedUserId = $db->table('users')->insertGetId([
                'username' => 'concurrent_erased',
                'email' => 'concurrent_erased@machine.local',
                'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim',
                'is_email_confirmed' => 1,
                'joined_at' => $now,
            ]);
            $replierUserId = $db->table('users')->insertGetId([
                'username' => 'concurrent_replier',
                'email' => 'concurrent_replier@machine.local',
                'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim',
                'is_email_confirmed' => 1,
                'joined_at' => $now,
            ]);

            $discussionId = $db->table('discussions')->insertGetId([
                'title' => 'Concurrent reply test discussion',
                'slug' => 'concurrent-reply-test-discussion',
                'created_at' => $now,
                'user_id' => $erasedUserId,
                'comment_count' => 1,
                'participant_count' => 1,
            ]);

            $firstPostId = $db->table('posts')->insertGetId([
                'discussion_id' => $discussionId,
                'number' => 1,
                'created_at' => $now,
                'user_id' => $erasedUserId,
                'type' => 'comment',
                'content' => '<t><p>Original post by erased user</p></t>',
            ]);
            $db->table('discussions')->where('id', $discussionId)->update([
                'first_post_id' => $firstPostId,
                'last_post_id' => $firstPostId,
                'last_posted_at' => $now,
                'last_posted_user_id' => $erasedUserId,
                'last_post_number' => 1,
            ]);

            $requestId = $db->table('gdpr_erasure')->insertGetId([
                'user_id' => $erasedUserId,
                'status' => ErasureRequest::STATUS_PROCESSING,
                'created_at' => $now->copy()->subDays(2),
                'user_confirmed_at' => $now->copy()->subDay(),
                'processed_mode' => ErasureRequest::MODE_DELETION,
                'processing_started_at' => $now,
                'auto_attempts' => 0,
                'requeue_attempts' => 0,
            ]);

            $config = $db->getConfig();
            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                $config['host'] ?? '127.0.0.1',
                (int) ($config['port'] ?? 3306),
                $config['database']
            );
            $secondPdo = new PDO($dsn, (string) ($config['username'] ?? ''), (string) ($config['password'] ?? ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $prefix = $db->getTablePrefix();
            $replyPostId = null;
            $memberWriteError = null;
            $replyVisible = null;

            $container->make('events')->listen(Erasing::class, function () use ($db, $secondPdo, $prefix, $discussionId, $erasedUserId, $replierUserId, $now, &$replyPostId, &$memberWriteError, &$replyVisible): void {
                // Under REPEATABLE READ this fixes the snapshot, which then hides the reply below.
                $db->table('posts')->count();

                $secondPdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

                try {
                    $secondPdo->prepare(
                        "INSERT INTO `{$prefix}posts` (discussion_id, number, created_at, user_id, type, content) VALUES (?, 3, ?, ?, 'comment', '<t><p>By the erased user</p></t>')"
                    )->execute([$discussionId, $now->toDateTimeString(), $erasedUserId]);
                } catch (PDOException $e) {
                    $memberWriteError = $e->errorInfo[1] ?? null;
                }

                $stmt = $secondPdo->prepare(
                    "INSERT INTO `{$prefix}posts` (discussion_id, number, created_at, user_id, type, content) VALUES (?, 2, ?, ?, 'comment', '<t><p>Concurrent reply</p></t>')"
                );
                $stmt->execute([$discussionId, $now->toDateTimeString(), $replierUserId]);
                $replyPostId = (int) $secondPdo->lastInsertId();
                $replyVisible = $db->table('posts')->where('id', $replyPostId)->exists();
            });

            $job = new ErasureJob(ErasureRequest::find($requestId));
            $container->call([$job, 'handle']);

            $this->assertNotNull($replyPostId);
            $this->assertTrue($replyVisible, 'The erasure must run under READ COMMITTED.');
            $this->assertSame(1205, $memberWriteError, 'The erased user must not be able to write until the erasure is committed.');
            $this->assertNull(User::find($erasedUserId));
            $this->assertNotNull(Discussion::find($discussionId), 'Discussion with a concurrent reply committed during erasure must not be deleted.');
            $this->assertNotNull(Post::find($replyPostId), 'Concurrent reply committed during erasure must survive.');
        } finally {
            if ($db->transactionLevel() > 0) {
                $db->rollBack(0);
            }
            if ($discussionId !== null) {
                $db->table('posts')->where('discussion_id', $discussionId)->delete();
                $db->table('discussions')->where('id', $discussionId)->delete();
            }
            if ($requestId !== null) {
                $db->table('gdpr_erasure')->where('id', $requestId)->delete();
            }
            if ($erasedUserId !== null) {
                $db->table('users')->where('id', $erasedUserId)->delete();
            }
            if ($replierUserId !== null) {
                $db->table('users')->where('id', $replierUserId)->delete();
            }
            $db->beginTransaction();
        }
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
