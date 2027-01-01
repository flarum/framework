<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\notification;

use Carbon\Carbon;
use Closure;
use Flarum\Database\AbstractModel;
use Flarum\Extend;
use Flarum\Locale\TranslatorInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\MailableInterface;
use Flarum\Notification\NotificationMailer;
use Flarum\Notification\NotificationSyncer;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\QueryException;
use Illuminate\View\ViewException;
use Monolog\Handler\TestHandler;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Throwable;

/**
 * On the sync queue, emails are sent within the action that caused them.
 */
class FailedEmailTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /** @var int[] */
    protected array $mailed = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->extend((new Extend\Notification())->type(FailedEmailTestBlueprint::class, ['email']));

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'bob', 'email' => 'bob@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'carol', 'email' => 'carol@machine.local', 'is_email_confirmed' => 1],
            ],
        ]);
    }

    /**
     * @param Closure(User): void $send
     */
    protected function notify(Closure $send, ?BlueprintInterface $blueprint = null): void
    {
        $container = $this->app()->getContainer();

        $mailer = $this->createStub(NotificationMailer::class);
        $mailer->method('send')->willReturnCallback(function ($blueprint, User $user) use ($send): void {
            $send($user);
            $this->mailed[] = $user->id;
        });
        $container->instance(NotificationMailer::class, $mailer);

        $container->make(NotificationSyncer::class)->sync($blueprint ?? new FailedEmailTestBlueprint(), User::query()->orderBy('id')->findMany([2, 3, 4])->all());
    }

    protected function log(): TestHandler
    {
        $handler = new TestHandler();
        $this->app()->getContainer()->make('log')->pushHandler($handler);

        return $handler;
    }

    #[Test]
    public function a_failed_email_is_logged_and_the_other_recipients_get_theirs(): void
    {
        $log = $this->log();

        $this->notify(function (User $user): void {
            if ($user->id === 2) {
                throw new TransportException('550 no such user');
            }
        });

        $this->assertSame([3, 4], $this->mailed);
        $this->assertTrue($log->hasErrorThatContains('user #2 could not be sent: 550 no such user'));
    }

    /**
     * Each attempt may take as long as the connection's timeout, and one action
     * may send several notifications.
     */
    #[Test]
    public function a_mail_server_that_does_not_answer_is_not_waited_for_again(): void
    {
        $log = $this->log();
        $attempts = 0;
        $timeOut = function () use (&$attempts): void {
            $attempts++;
            Carbon::setTestNow(Carbon::now()->addMinute());

            throw new TransportException('Connection timed out');
        };

        Carbon::setTestNow(Carbon::now());

        try {
            $this->notify($timeOut);
            $this->assertTrue($log->hasErrorThatContains('2 more'));

            $this->notify($timeOut);
            $this->assertSame(1, $attempts);

            // A long-running process doesn't give up for good.
            Carbon::setTestNow(Carbon::now()->addMinutes(2));
            $this->notify($timeOut);
            $this->assertSame(2, $attempts);
        } finally {
            Carbon::setTestNow();
        }
    }

    #[Test]
    public function an_email_that_cannot_be_serialized_is_logged(): void
    {
        $log = $this->log();

        $this->notify(fn () => null, new class extends FailedEmailTestBlueprint {
        });

        $this->assertSame([], $this->mailed);
        $this->assertTrue($log->hasErrorThatContains('could not be sent'));
    }

    /**
     * It may have ended the transaction that the action runs in.
     */
    #[Test]
    #[DataProvider('failedQueries')]
    public function a_failed_query_still_fails_the_action(Throwable $failure): void
    {
        $this->expectExceptionObject($failure);

        $this->notify(fn () => throw $failure);
    }

    public static function failedQueries(): array
    {
        $query = new QueryException('flarum', 'select 1', [], new PDOException('Deadlock found'));

        return [
            'directly' => [$query],
            'in an email view' => [new ViewException('In a layout', previous: new ViewException('In a view', previous: $query))],
        ];
    }

    #[Test]
    public function an_email_that_cannot_be_queued_still_fails_the_action(): void
    {
        $queue = $this->createStub(Queue::class);
        $queue->method('push')->willThrowException(new RuntimeException('The queue is down'));
        $this->app()->getContainer()->instance(Queue::class, $queue);

        $this->expectExceptionMessage('The queue is down');

        $this->notify(fn () => null);
    }

    #[Test]
    public function the_test_email_still_shows_its_error(): void
    {
        $this->setting('mail_driver', 'smtp');
        $this->setting('mail_host', '127.0.0.1');
        $this->setting('mail_port', '1');

        $response = $this->send($this->request('POST', '/api/mail/test', ['authenticatedAs' => 1]));

        $this->assertSame(500, $response->getStatusCode());
    }
}

class FailedEmailTestBlueprint implements BlueprintInterface, MailableInterface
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
        return 'failedEmailTest';
    }

    public static function getSubjectModel(): string
    {
        return 'failedEmailTestSubjectModel';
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
