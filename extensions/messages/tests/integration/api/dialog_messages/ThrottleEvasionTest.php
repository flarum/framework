<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Tests\integration\api\dialog_messages;

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Messages\Dialog;
use Flarum\Messages\DialogMessageThrottler;
use Flarum\Messages\Testing\CapturesSentMail;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Mail\Events\MessageSending;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;
use Throwable;

/**
 * Taking away what a member sent must not give them their allowance back.
 */
class ThrottleEvasionTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use CapturesSentMail;

    protected const SENDER = 3;

    /** The first of forty members to write to. */
    protected const FIRST = 100;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-flags', 'flarum-messages');

        $users = [['id' => self::SENDER, 'username' => 'sender', 'email' => 'sender@machine.local', 'is_email_confirmed' => 1]];

        foreach (range(0, 39) as $i) {
            $id = self::FIRST + $i;
            $users[] = ['id' => $id, 'username' => "member$id", 'email' => "member$id@machine.local", 'is_email_confirmed' => 1];
        }

        $this->prepareDatabase([User::class => $users]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function allowedRepeatedQueries(): array
    {
        $grammar = $this->database()->getQueryGrammar();

        return [
            // An email job per recipient restores its recipient: separate jobs
            // on a queue, run within the request on the tests' sync queue.
            'from '.$grammar->wrapTable('users').' where '.$grammar->wrap('users.id').' = ? limit ?',
        ];
    }

    /** @param int[] $userIds */
    protected function users(array $userIds): array
    {
        return array_map(fn (int $id): array => ['id' => (string) $id], $userIds);
    }

    /** @param int[] $to */
    protected function open(array $to, int $as = self::SENDER): array
    {
        $response = $this->send($this->request('POST', '/api/dialog-messages', ['authenticatedAs' => $as, 'json' => [
            'data' => ['type' => 'dialog-messages', 'attributes' => ['content' => 'Buy this', 'users' => $this->users($to)]],
        ]]));
        $body = json_decode($response->getBody()->getContents(), true);

        return [$response->getStatusCode(), (int) ($body['data']['relationships']['dialog']['data']['id'] ?? 0), (int) ($body['data']['id'] ?? 0)];
    }

    /** @param int[] $userIds */
    protected function members(string $action, int $dialogId, array $userIds): int
    {
        return $this->send($this->request('POST', "/api/dialogs/$dialogId/$action", ['authenticatedAs' => self::SENDER, 'json' => [
            'data' => ['attributes' => ['users' => $this->users($userIds)]],
        ]]))->getStatusCode();
    }

    protected function leave(int $dialogId, int $as = self::SENDER): int
    {
        return $this->send($this->request('POST', "/api/dialogs/$dialogId/leave", ['authenticatedAs' => $as]))->getStatusCode();
    }

    #[Test]
    public function emptying_and_leaving_a_group_does_not_end_the_pause(): void
    {
        [$status, $dialog] = $this->open([100, 101]);
        $this->assertSame(201, $status);
        $this->assertSame(200, $this->members('remove-members', $dialog, [100, 101]));
        $this->assertSame(204, $this->leave($dialog));

        $this->assertSame(429, $this->open([102, 103])[0]);
    }

    #[Test]
    public function emptying_and_leaving_groups_does_not_get_around_the_limit_on_people(): void
    {
        $this->captureSentMail();

        $statuses = [];

        // Three people a round, twenty allowed.
        foreach (range(0, 6) as $round) {
            $to = range(self::FIRST + $round * 3, self::FIRST + $round * 3 + 2);
            [$statuses[], $dialog] = $this->open($to);

            if ($dialog) {
                $this->members('remove-members', $dialog, $to);
                $this->leave($dialog);
            }

            Carbon::setTestNow(Carbon::now()->addMinute());
        }

        $this->assertSame([201, 201, 201, 201, 201, 201, 429], $statuses);
        $this->assertCount(18, $this->sent);
        $this->assertSame(0, Dialog::query()->count());

        // Not for good.
        Carbon::setTestNow(Carbon::now()->addHour());
        $this->assertSame(201, $this->open([138])[0]);
    }

    #[Test]
    public function deleting_messages_for_good_does_not_get_around_the_limit_on_conversations(): void
    {
        $this->prepareDatabase(['group_permission' => [['permission' => 'dialog.deleteMessages', 'group_id' => Group::MEMBER_ID]]]);

        $opened = 0;

        while ($opened < 15) {
            [$status, , $message] = $this->open([self::FIRST + $opened]);

            if ($status !== 201) {
                break;
            }

            $opened++;
            $this->send($this->request('DELETE', "/api/dialog-messages/$message", ['authenticatedAs' => self::SENDER]));
            Carbon::setTestNow(Carbon::now()->addMinute());
        }

        $this->assertSame(DialogMessageThrottler::$newDialogsPerHour, $opened);
        $this->assertSame(0, Dialog::query()->count());
    }

    /** @var string[] */
    protected array $failed = [];

    protected function failSendingWith(Throwable $failure): void
    {
        $this->extend((new Extend\Event())->listen(MessageSending::class, function (MessageSending $event) use ($failure): void {
            $this->failed[] = $event->message->getTo()[0]->getAddress();

            throw $failure;
        }));
    }

    #[Test]
    public function a_message_is_sent_when_its_emails_fail(): void
    {
        $this->failSendingWith(new TransportException('Recipient refused'));

        $this->assertSame(201, $this->open([100, 101])[0]);
        $this->assertSame(1, Dialog::query()->count());
        $this->assertEqualsCanonicalizing(['member100@machine.local', 'member101@machine.local'], $this->failed);
    }

    #[Test]
    public function a_message_counts_even_when_sending_its_emails_ends_in_an_error(): void
    {
        $this->failSendingWith(new PDOException('The database has gone away'));

        $this->assertSame(500, $this->open([100, 101])[0]);

        $dialog = (int) Dialog::query()->value('id');
        $this->assertSame(200, $this->members('remove-members', $dialog, [100, 101]));
        $this->assertSame(204, $this->leave($dialog));

        $this->assertSame(429, $this->open([102, 103])[0]);
    }

    #[Test]
    public function a_message_that_is_refused_costs_nothing(): void
    {
        $this->assertSame(422, $this->open([999])[0]);
        $this->assertSame(201, $this->open([100])[0]);
    }

    #[Test]
    public function people_added_to_a_group_still_count_once_it_is_gone(): void
    {
        $statuses = [];

        // Eight people a round, twenty allowed: the third is one too many.
        foreach ([100, 108, 116] as $first) {
            [$status, $dialog] = $this->open([$first, $first + 1]);
            $statuses[] = $status;

            if ($status !== 201) {
                break;
            }

            Carbon::setTestNow(Carbon::now()->addMinute());
            $statuses[] = $this->members('add-members', $dialog, range($first + 2, $first + 7));
            $this->members('remove-members', $dialog, range($first, $first + 7));
            $this->assertSame(204, $this->leave($dialog));
        }

        $this->assertSame([201, 200, 201, 200, 201, 429], $statuses);
    }

    #[Test]
    public function a_group_kept_for_a_report_still_counts(): void
    {
        [, $dialog, $message] = $this->open([100, 101]);
        $this->report($message);
        $this->members('remove-members', $dialog, [100, 101]);
        $this->leave($dialog);

        $this->assertSame(1, Dialog::query()->count());
        $this->assertSame(429, $this->open([102, 103])[0]);
    }

    protected function report(int $messageId): void
    {
        $response = $this->send($this->request('POST', '/api/dialog-message-flags', ['authenticatedAs' => 100, 'json' => [
            'data' => ['type' => 'dialog-message-flags', 'attributes' => ['reason' => 'spam'], 'relationships' => ['message' => ['data' => ['type' => 'dialog-messages', 'id' => (string) $messageId]]]],
        ]]));
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    }

    #[Test]
    public function recipients_leaving_changes_nothing(): void
    {
        [, $dialog] = $this->open([100, 101]);
        $this->leave($dialog, 100);
        $this->leave($dialog, 101);

        $this->assertSame(429, $this->open([102, 103])[0]);
        $this->assertSame(2, (int) Dialog::query()->value('recipient_count'));
    }

    #[Test]
    public function deleting_ones_own_message_does_not_end_the_pause(): void
    {
        $this->setting('flarum-messages.allow_delete_own_messages', '-1');

        [, , $message] = $this->open([100]);
        $response = $this->send($this->request('PATCH', "/api/dialog-messages/$message", ['authenticatedAs' => self::SENDER, 'json' => [
            'data' => ['type' => 'dialog-messages', 'id' => (string) $message, 'attributes' => ['isHidden' => true]],
        ]]));
        $this->assertSame(200, $response->getStatusCode());

        $this->assertSame(429, $this->open([102])[0]);
        $this->assertSame(403, $this->send($this->request('DELETE', "/api/dialog-messages/$message", ['authenticatedAs' => self::SENDER]))->getStatusCode());
    }

    #[Test]
    public function deleting_messages_for_good_does_not_end_the_pause(): void
    {
        $this->prepareDatabase(['group_permission' => [['permission' => 'dialog.deleteMessages', 'group_id' => Group::MEMBER_ID]]]);

        [, , $message] = $this->open([100]);
        $this->assertSame(204, $this->send($this->request('DELETE', "/api/dialog-messages/$message", ['authenticatedAs' => self::SENDER]))->getStatusCode());

        $this->assertSame(429, $this->open([102])[0]);
    }

    #[Test]
    public function with_groups_turned_off_there_is_nothing_to_leave(): void
    {
        $this->setting('flarum-messages.max_recipients', '1');

        $this->assertSame(422, $this->open([100, 101])[0]);
        [$status, $dialog] = $this->open([100]);
        $this->assertSame(201, $status);
        $this->assertSame(403, $this->leave($dialog));
        $this->assertSame(429, $this->open([102])[0]);
    }
}
