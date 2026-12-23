<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Suspend\Tests\integration\api\users;

use Carbon\Carbon;
use Flarum\Http\AccessToken;
use Flarum\Suspend\Event\SessionsTerminated;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Test;

class SuspensionEndsSessionsTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-suspend');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'bystander', 'email' => 'bystander@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'suspended', 'email' => 'suspended@machine.local', 'is_email_confirmed' => 1, 'suspended_until' => Carbon::now()->addWeek()],
            ],
            AccessToken::class => [
                ['id' => 1, 'token' => 'a', 'user_id' => 2, 'last_activity_at' => Carbon::now(), 'type' => 'session'],
                ['id' => 2, 'token' => 'b', 'user_id' => 2, 'last_activity_at' => Carbon::now(), 'type' => 'session_remember'],
                ['id' => 3, 'token' => 'c', 'user_id' => 2, 'last_activity_at' => Carbon::now(), 'type' => 'developer'],
                ['id' => 4, 'token' => 'd', 'user_id' => 3, 'last_activity_at' => Carbon::now(), 'type' => 'session'],
                ['id' => 5, 'token' => 'e', 'user_id' => 4, 'last_activity_at' => Carbon::now(), 'type' => 'session'],
            ],
        ]);
    }

    #[Test]
    public function suspending_through_the_api_ends_the_users_sessions()
    {
        $response = $this->send(
            $this->request('PATCH', '/api/users/2', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'users',
                        'attributes' => [
                            'suspendedUntil' => Carbon::now()->addDay(),
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertRemainingTokens([3, 4, 5]);
    }

    #[Test]
    public function suspending_by_saving_the_model_ends_the_users_sessions()
    {
        $this->app();

        $user = User::findOrFail(2);
        $user->suspended_until = Carbon::now()->addYears(20);
        $user->save();

        $this->assertRemainingTokens([3, 4, 5]);
    }

    #[Test]
    public function saving_the_suspended_user_again_keeps_sessions_started_since()
    {
        $this->app();

        $user = User::findOrFail(2);
        $user->suspended_until = Carbon::now()->addDay();
        $user->save();

        AccessToken::query()->insert(['id' => 6, 'token' => 'f', 'user_id' => 2, 'created_at' => Carbon::now(), 'last_activity_at' => Carbon::now(), 'type' => 'session']);
        $user->save();

        $this->assertRemainingTokens([3, 4, 5, 6]);
    }

    #[Test]
    public function unsuspending_keeps_the_users_sessions()
    {
        $this->app();

        $user = User::findOrFail(4);
        $user->suspended_until = null;
        $user->save();

        $this->assertRemainingTokens([1, 2, 3, 4, 5]);
    }

    #[Test]
    public function changing_the_date_of_an_active_suspension_keeps_the_users_sessions()
    {
        $response = $this->send(
            $this->request('PATCH', '/api/users/4', [
                'authenticatedAs' => 1,
                'json' => [
                    'data' => [
                        'type' => 'users',
                        'attributes' => [
                            'suspendedUntil' => Carbon::now()->addDays(3),
                            'suspendMessage' => 'Fixed a typo.',
                        ],
                    ],
                ],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode(), (string) $response->getBody());
        $this->assertRemainingTokens([1, 2, 3, 4, 5]);
    }

    #[Test]
    public function a_suspension_date_in_the_past_keeps_the_users_sessions()
    {
        $this->app();

        $user = User::findOrFail(2);
        $user->suspended_until = Carbon::now()->subDay();
        $user->save();

        $this->assertRemainingTokens([1, 2, 3, 4, 5]);
    }

    #[Test]
    public function changing_only_the_suspension_message_keeps_the_users_sessions()
    {
        $this->app();

        $user = User::findOrFail(4);
        $user->suspend_message = 'Read the rules.';
        $user->save();

        $this->assertRemainingTokens([1, 2, 3, 4, 5]);
    }

    #[Test]
    public function becoming_suspended_dispatches_sessions_terminated_once_the_tokens_are_gone()
    {
        $this->app();

        $dispatched = [];
        $this->app()->getContainer()->make(Dispatcher::class)->listen(
            SessionsTerminated::class,
            function (SessionsTerminated $event) use (&$dispatched): void {
                $dispatched[] = [$event->user->id, AccessToken::query()->where('user_id', 2)->pluck('type')->all()];
            }
        );

        $user = User::findOrFail(2);
        $user->suspended_until = Carbon::now()->addDay();
        $user->save();

        $user->suspend_message = 'Read the rules.';
        $user->save();

        $this->assertSame([[2, ['developer']]], $dispatched);
    }

    protected function assertRemainingTokens(array $ids): void
    {
        // Leaves out the tokens that authenticatedAs creates for the admin.
        $this->assertEqualsCanonicalizing($ids, AccessToken::query()->whereIn('user_id', [2, 3, 4])->pluck('id')->all());
    }
}
