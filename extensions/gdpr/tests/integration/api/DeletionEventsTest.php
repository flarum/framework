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
use Flarum\Extend\Event;
use Flarum\Gdpr\Console\ProcessEraseRequests;
use Flarum\Gdpr\Events\Erased;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Group\Group;
use Flarum\Locale\LocaleManager;
use Flarum\Post\Post;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Event\Deleted;
use Flarum\User\Event\Deleting;
use Flarum\User\Event\EmailChanged;
use Flarum\User\Event\Renamed;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Mail\Events\MessageSending;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class DeletionEventsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    /** @var object[] */
    private array $dispatched = [];

    /** @var array<class-string, callable(object): void> */
    private array $onDispatch = [];

    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr');

        $this->setting('mail_driver', 'log');
        $this->setting('flarum-gdpr.allow-deletion', true);

        foreach ([Deleting::class, Deleted::class, Renamed::class, EmailChanged::class] as $class) {
            $this->extend((new Event())->listen($class, function (object $event) use ($class): void {
                $this->dispatched[] = $event;

                if (isset($this->onDispatch[$class])) {
                    ($this->onDispatch[$class])($event);
                }
            }));
        }

        $this->prepareDatabase([
            User::class => [
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'erased', 'email' => 'erased@machine.local', 'is_email_confirmed' => 1, 'preferences' => json_encode(['locale' => 'de'])],
            ],
            'group_user' => [
                ['user_id' => 3, 'group_id' => Group::MODERATOR_ID],
            ],
            'group_permission' => [
                ['permission' => 'processErasure', 'group_id' => Group::MODERATOR_ID],
            ],
            Discussion::class => [
                ['id' => 1, 'title' => 'Theirs', 'user_id' => 5, 'first_post_id' => 1, 'last_post_id' => 1, 'comment_count' => 1, 'created_at' => Carbon::now()],
            ],
            Post::class => [
                ['id' => 1, 'discussion_id' => 1, 'number' => 1, 'user_id' => 5, 'type' => 'comment', 'content' => '<t><p>Text</p></t>', 'created_at' => Carbon::now()],
            ],
            'gdpr_erasure' => [
                ['id' => 1, 'user_id' => 5, 'verification_token' => 'abc123', 'status' => ErasureRequest::STATUS_USER_CONFIRMED, 'created_at' => Carbon::now()->subDays(31), 'user_confirmed_at' => Carbon::now()->subDays(31)],
            ],
        ]);
    }

    private function deleteUser(int $actorId = 1, string $mode = ErasureRequest::MODE_DELETION): ResponseInterface
    {
        return $this->send($this->request('DELETE', '/api/users/5', [
            'authenticatedAs' => $actorId,
            'json' => ['gdprMode' => $mode],
        ]));
    }

    /**
     * @return array{Deleting, Deleted}
     */
    private function assertDeletionEventsDispatchedOnce(): array
    {
        $this->assertSame([Deleting::class, Deleted::class], array_map(get_class(...), $this->dispatched));

        return $this->dispatched;
    }

    #[Test]
    public function deleting_a_user_dispatches_cores_events_with_the_admin_as_actor(): void
    {
        $level = $this->database()->transactionLevel();
        $seen = [];

        $this->onDispatch[Deleting::class] = $this->onDispatch[Deleted::class] = function (object $event) use (&$seen): void {
            $seen[$event::class] = [
                'transactions' => $this->database()->transactionLevel(),
                'user' => User::query()->whereKey(5)->exists(),
                'post' => Post::query()->whereKey(1)->exists(),
            ];
        };

        $response = $this->deleteUser();
        $this->assertEquals(204, $response->getStatusCode(), (string) $response->getBody());

        $this->assertSame([
            Deleting::class => ['transactions' => $level + 1, 'user' => true, 'post' => true],
            Deleted::class => ['transactions' => $level, 'user' => false, 'post' => false],
        ], $seen);

        [$deleting, $deleted] = $this->assertDeletionEventsDispatchedOnce();

        $this->assertSame(1, $deleting->actor->id);
        $this->assertSame(1, $deleted->actor->id);
        $this->assertSame(5, $deleted->user->id);
        $this->assertSame('erased', $deleted->user->username);
        $this->assertFalse($deleted->user->exists);
    }

    #[Test]
    public function processing_a_request_dispatches_them_with_the_processor_as_actor(): void
    {
        $response = $this->send($this->request('PATCH', '/api/user-erasure-requests/1', [
            'authenticatedAs' => 3,
            'json' => ['data' => ['attributes' => ['processedMode' => ErasureRequest::MODE_DELETION]]],
        ]));
        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());

        [$deleting, $deleted] = $this->assertDeletionEventsDispatchedOnce();

        $this->assertSame(3, $deleting->actor->id);
        $this->assertSame(3, $deleted->actor->id);
    }

    #[Test]
    public function the_scheduled_task_dispatches_them_without_an_actor(): void
    {
        $this->setting('flarum-gdpr.default-erasure', ErasureRequest::MODE_DELETION);

        $this->app()->getContainer()->call([new ProcessEraseRequests(), 'handle']);

        [$deleting, $deleted] = $this->assertDeletionEventsDispatchedOnce();

        $this->assertInstanceOf(Guest::class, $deleting->actor);
        $this->assertNull($deleted->actor);
    }

    #[Test]
    public function an_admin_deleting_their_own_account_is_the_actor(): void
    {
        $this->prepareDatabase([
            'group_user' => [
                ['user_id' => 5, 'group_id' => Group::ADMINISTRATOR_ID],
            ],
        ]);

        $this->assertEquals(204, $this->deleteUser(actorId: 5)->getStatusCode());

        [$deleting, $deleted] = $this->assertDeletionEventsDispatchedOnce();

        $this->assertSame(5, $deleting->actor->id);
        $this->assertSame(5, $deleted->actor->id);
    }

    #[Test]
    public function anonymizing_dispatches_nothing_that_carries_the_old_username_or_email(): void
    {
        $this->assertEquals(204, $this->deleteUser(mode: ErasureRequest::MODE_ANONYMIZATION)->getStatusCode());

        $this->assertTrue(User::query()->findOrFail(5)->anonymized);
        $this->assertSame([], $this->dispatched);
    }

    #[Test]
    public function an_erasure_that_is_rolled_back_does_not_announce_a_deletion(): void
    {
        $shouldFail = true;
        $userWasGone = null;

        // The last write of the erasure, after the user is deleted.
        $this->extend((new Event())->listen('eloquent.saving: '.ErasureRequest::class, function (ErasureRequest $request) use (&$shouldFail, &$userWasGone): void {
            if ($shouldFail && $request->processed_at !== null) {
                $userWasGone = User::query()->whereKey(5)->doesntExist();

                throw new RuntimeException('Erasure failure.');
            }
        }));

        $this->assertEquals(500, $this->deleteUser()->getStatusCode());

        $this->assertTrue($userWasGone);
        $this->assertNotNull(User::query()->find(5));
        $this->assertSame([Deleting::class], array_map(get_class(...), $this->dispatched));

        $shouldFail = false;
        $this->dispatched = [];
        $this->assertEquals(204, $this->deleteUser()->getStatusCode());

        $this->assertDeletionEventsDispatchedOnce();
    }

    #[Test]
    public function a_deleting_listener_can_stop_the_erasure(): void
    {
        $this->onDispatch[Deleting::class] = fn () => throw new RuntimeException('Not this one.');

        $this->assertEquals(500, $this->deleteUser()->getStatusCode());

        $this->assertNotNull(User::query()->find(5));
        $this->assertNotNull(Post::query()->find(1));
        $this->assertSame([Deleting::class], array_map(get_class(...), $this->dispatched));
    }

    #[Test]
    public function a_failing_deleted_listener_does_not_fail_the_committed_erasure(): void
    {
        $mails = 0;
        $this->extend((new Event())->listen(MessageSending::class, function () use (&$mails): void {
            $mails++;
        }));
        $this->onDispatch[Deleted::class] = fn () => throw new RuntimeException('Broken listener.');

        $this->assertEquals(204, $this->deleteUser()->getStatusCode());

        $this->assertDeletionEventsDispatchedOnce();
        $this->assertNull(User::query()->find(5));
        $this->assertNull(Discussion::query()->find(1));
        $this->assertNotNull(ErasureRequest::query()->findOrFail(1)->processed_at);
        $this->assertSame(1, $mails);
    }

    #[Test]
    public function work_a_deleting_listener_defers_cannot_prevent_the_announcements(): void
    {
        $sent = [];

        foreach ([Erased::class, Deleted::class, MessageSending::class] as $class) {
            $this->extend((new Event())->listen($class, function () use ($class, &$sent): void {
                $sent[] = $class;
            }));
        }

        $this->onDispatch[Deleting::class] = fn () => $this->database()->afterCommit(
            fn () => throw new RuntimeException('Broken callback.')
        );

        $this->deleteUser();

        $this->assertNull(User::query()->find(5));
        $this->assertSame([Erased::class, Deleted::class, MessageSending::class], $sent);
    }

    #[Test]
    public function listeners_do_not_run_in_the_erased_members_locale(): void
    {
        $locales = $this->app()->getContainer()->make(LocaleManager::class);
        $locales->addLocale('de', 'Deutsch');
        $locales->setLocale('fr');

        $seen = [];
        $this->onDispatch[Deleting::class] = $this->onDispatch[Deleted::class] = function () use ($locales, &$seen): void {
            $seen[] = $locales->getLocale();
        };

        $this->assertEquals(204, $this->deleteUser()->getStatusCode());

        $this->assertSame(['fr', 'fr'], $seen);
        $this->assertSame('fr', $locales->getLocale());
    }
}
