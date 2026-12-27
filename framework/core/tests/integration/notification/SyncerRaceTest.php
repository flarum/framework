<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\notification;

use Closure;
use Fiber;
use Flarum\Database\AbstractModel;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Job\SendEmailNotificationJob;
use Flarum\Notification\Job\SendNotificationsJob;
use Flarum\Notification\MailableInterface;
use Flarum\Notification\Notification;
use Flarum\Notification\NotificationMailer;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;

class SyncerRaceTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'recipient', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'recipient@machine.local', 'is_email_confirmed' => 1],
            ],
        ]);
    }

    #[Test]
    public function send_notifications_job_is_idempotent_for_repeated_runs(): void
    {
        // Race scenario from #4622: under a queued driver,
        // NotificationSyncer::sync() queues a SendNotificationsJob, then
        // BEFORE that job runs the syncer is called again (e.g. from a
        // Revised event quickly following Posted). The second sync()
        // reads the DB, sees no row yet, and queues a SECOND
        // SendNotificationsJob with the same recipient. Without
        // idempotence at insert-time, both jobs run and INSERT, producing
        // duplicate rows.
        $this->app();

        $blueprint = new TestBlueprint();
        $recipient = User::find(3);

        (new SendNotificationsJob($blueprint, [$recipient]))->handle();
        (new SendNotificationsJob($blueprint, [$recipient]))->handle();
        (new SendNotificationsJob($blueprint, [$recipient]))->handle();

        $count = Notification::query()
            ->where('type', $blueprint::getType())
            ->where('user_id', $recipient->id)
            ->count();

        $this->assertEquals(1, $count, 'SendNotificationsJob is not idempotent — repeated runs created duplicate rows.');
    }

    #[Test]
    public function send_notifications_job_still_inserts_new_recipients_alongside_existing(): void
    {
        // A SendNotificationsJob may carry a mix of recipients: some that
        // already have a row (from an earlier job that ran) and some that
        // don't. The idempotence check must skip only the former and insert
        // the latter — not skip the entire batch.
        $this->app();

        $blueprint = new TestBlueprint();
        $existing = User::find(3);
        $newRecipient = User::find(2);

        // Pre-populate a row for the existing recipient.
        Notification::notify([$existing], $blueprint);

        // Run a job with both — should not duplicate the existing one, but
        // SHOULD insert a row for the new recipient.
        (new SendNotificationsJob($blueprint, [$existing, $newRecipient]))->handle();

        $existingCount = Notification::query()
            ->where('type', $blueprint::getType())
            ->where('user_id', $existing->id)
            ->count();
        $newCount = Notification::query()
            ->where('type', $blueprint::getType())
            ->where('user_id', $newRecipient->id)
            ->count();

        $this->assertEquals(1, $existingCount, 'Existing recipient was duplicated.');
        $this->assertEquals(1, $newCount, 'New recipient was not inserted.');
    }

    #[Test]
    public function send_email_notification_job_is_idempotent_for_repeated_runs(): void
    {
        // Same race, email half: the EmailNotificationDriver queues a
        // SendEmailNotificationJob per-recipient per-call to sync(). When
        // sync() is called twice before the first SendNotificationsJob has
        // run, two SendEmailNotificationJobs land in the queue for the
        // same recipient. Even after the first SendNotificationsJob
        // INSERTs the row, the second SendEmailNotificationJob still runs
        // and (without idempotence) sends a duplicate email.
        $this->app();

        $blueprint = new TestBlueprintMailable();
        $recipient = User::find(3);

        // Swap the mailer for a test double that counts send() calls.
        $mailer = new CountingNotificationMailer();
        $this->app()->getContainer()->instance(NotificationMailer::class, $mailer);

        // Pre-insert the notification row to simulate "the first job ran."
        Notification::notify([$recipient], $blueprint);

        $cache = $this->app()->getContainer()->make(CacheRepository::class);

        (new SendEmailNotificationJob($blueprint, $recipient))->handle($mailer, $cache);
        (new SendEmailNotificationJob($blueprint, $recipient))->handle($mailer, $cache);

        $this->assertEquals(1, $mailer->sentCount, 'SendEmailNotificationJob is not idempotent — repeated runs sent duplicate emails.');
    }

    #[Test]
    public function separate_jobs_for_the_same_notification_still_email_once(): void
    {
        // The real #4622 race is two *different* blueprint instances of the
        // same event — Posted builds one, an immediately-following Revised
        // builds another, both wrapping the same subject with the same data.
        // They are the same notification and must still be deduplicated to a
        // single email, even though they are not the same object.
        $this->app();

        $recipient = User::find(3);

        $mailer = new CountingNotificationMailer();
        $this->app()->getContainer()->instance(NotificationMailer::class, $mailer);

        $cache = $this->app()->getContainer()->make(CacheRepository::class);

        $posted = new TestBlueprintMailable(['post' => 1]);
        $revised = new TestBlueprintMailable(['post' => 1]);

        (new SendEmailNotificationJob($posted, $recipient))->handle($mailer, $cache);
        (new SendEmailNotificationJob($revised, $recipient))->handle($mailer, $cache);

        $this->assertEquals(1, $mailer->sentCount, 'Two jobs for the same notification sent duplicate emails.');
    }

    #[Test]
    public function distinct_notifications_of_the_same_type_both_email_the_recipient(): void
    {
        // The idempotence guard must not swallow a genuinely different
        // notification that happens to share a type and recipient with a recent
        // one — e.g. a GDPR erasure request made, cancelled, then made again
        // within the lock's lifetime. Each carries its own data, so each must
        // send its own email.
        $this->app();

        $recipient = User::find(3);

        $mailer = new CountingNotificationMailer();
        $this->app()->getContainer()->instance(NotificationMailer::class, $mailer);

        $cache = $this->app()->getContainer()->make(CacheRepository::class);

        $first = new TestBlueprintMailable(['request' => 1]);
        $second = new TestBlueprintMailable(['request' => 2]);

        (new SendEmailNotificationJob($first, $recipient))->handle($mailer, $cache);
        (new SendEmailNotificationJob($second, $recipient))->handle($mailer, $cache);

        $this->assertEquals(2, $mailer->sentCount, 'A distinct notification of the same type was suppressed.');
    }

    #[Test]
    public function a_failed_notification_email_is_sent_when_the_job_is_retried(): void
    {
        $this->config('queue', ['driver' => 'database']);

        $container = $this->app()->getContainer();
        $mailer = new CountingNotificationMailer();
        $mailer->failures = 1;
        $container->instance(NotificationMailer::class, $mailer);

        $queue = $container->make(Queue::class);
        $queue->push(new SendEmailNotificationJob(new TestBlueprintMailable(), User::find(3)));

        $worker = $container->make(Worker::class);
        $options = new WorkerOptions(sleep: 0, maxTries: 2);

        $worker->runNextJob('flarum', 'default', $options);
        $this->assertEquals(0, $mailer->sentCount);
        $this->assertEquals(1, $queue->size(), 'The failed job was not put back on the queue.');

        $worker->runNextJob('flarum', 'default', $options);
        $this->assertEquals(1, $mailer->sentCount, 'The retry did not send the email.');
        $this->assertEquals(0, $queue->size());
    }

    #[Test]
    public function a_duplicate_job_sends_the_email_when_the_first_one_failed(): void
    {
        $this->app();

        $mailer = new CountingNotificationMailer();
        $mailer->failures = 1;

        try {
            $this->runEmailJob('first', $mailer);
            $this->fail('The failure to send was swallowed.');
        } catch (TransportException) {
        }

        $this->runEmailJob('duplicate', $mailer);
        $this->assertEquals(1, $mailer->sentCount, 'The duplicate did not send the email.');

        $this->runEmailJob('first', $mailer);
        $this->assertEquals(1, $mailer->sentCount, 'The retry sent the email again.');
    }

    /**
     * A worker that is killed or times out mid-send throws nothing.
     */
    #[Test]
    public function a_job_whose_worker_was_killed_while_sending_sends_the_email_when_retried(): void
    {
        $this->app();

        $mailer = new CountingNotificationMailer();
        $mailer->duringSend = fn () => Fiber::suspend();

        $killed = new Fiber(fn () => $this->runEmailJob('first', $mailer));
        $killed->start();
        $this->assertTrue($killed->isSuspended());

        $mailer->duringSend = null;

        $this->runEmailJob('duplicate', $mailer);
        $this->assertEquals(0, $mailer->sentCount, 'A duplicate sent the email while the first job was sending it.');

        $this->runEmailJob('first', $mailer);
        $this->assertEquals(1, $mailer->sentCount, 'The retry did not send the email.');

        $this->runEmailJob('duplicate', $mailer);
        $this->assertEquals(1, $mailer->sentCount, 'A duplicate sent the email again after the retry.');
    }

    #[Test]
    public function the_email_is_sent_when_the_cache_store_does_not_support_locks(): void
    {
        $this->app();

        $mailer = new CountingNotificationMailer();
        $cache = new Repository($this->createStub(Store::class));

        $this->runEmailJob('first', $mailer, $cache);

        $this->assertEquals(1, $mailer->sentCount);
    }

    /**
     * Each call builds the job anew, as a worker does from the queue's payload.
     */
    protected function runEmailJob(string $uuid, NotificationMailer $mailer, ?CacheRepository $cache = null): void
    {
        $queued = $this->createStub(Job::class);
        $queued->method('uuid')->willReturn($uuid);

        (new SendEmailNotificationJob(new TestBlueprintMailable(), User::find(3)))
            ->setJob($queued)
            ->handle($mailer, $cache ?? $this->app()->getContainer()->make(CacheRepository::class));
    }
}

class TestBlueprint implements BlueprintInterface, AlertableInterface
{
    public function getFromUser(): ?User
    {
        return null;
    }

    public function getSubject(): ?AbstractModel
    {
        return null;
    }

    public function getData(): ?array
    {
        return null;
    }

    public static function getType(): string
    {
        return 'syncerRaceTest';
    }

    public static function getSubjectModel(): string
    {
        return 'syncerRaceTestSubjectModel';
    }
}

class TestBlueprintMailable extends TestBlueprint implements MailableInterface
{
    public function __construct(private readonly ?array $data = null)
    {
    }

    public function getData(): ?array
    {
        return $this->data;
    }

    public static function getType(): string
    {
        return 'syncerRaceTestMailable';
    }

    public function getEmailSubject(TranslatorInterface $translator): string
    {
        return 'Test';
    }

    public function getEmailViews(): array
    {
        return ['text' => 'unused', 'html' => 'unused'];
    }
}

class CountingNotificationMailer extends NotificationMailer
{
    public int $sentCount = 0;

    public int $failures = 0;

    public ?Closure $duringSend = null;

    public function __construct()
    {
        // Intentionally skip parent constructor — we don't need its deps.
    }

    public function send(MailableInterface&BlueprintInterface $blueprint, User $user): void
    {
        if ($this->failures > 0) {
            $this->failures--;

            throw new TransportException('The mail server is unavailable.');
        }

        if ($this->duringSend) {
            ($this->duringSend)();
        }

        $this->sentCount++;
    }
}
