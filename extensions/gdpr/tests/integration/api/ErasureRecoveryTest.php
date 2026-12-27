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
use Flarum\Gdpr\Events\Erasing;
use Flarum\Gdpr\Extend\UserData;
use Flarum\Gdpr\Jobs\ErasureJob;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionProperty;
use RuntimeException;

class ErasureRecoveryTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    public function setUp(): void
    {
        parent::setUp();

        FailingType::$failing = true;

        $this->extension('flarum-gdpr');
        $this->extend((new UserData())->addType(FailingType::class));

        $this->setting('mail_driver', 'log');
        $this->setting('flarum-gdpr.allow-deletion', true);
        $this->setting('flarum-gdpr.default-erasure', ErasureRequest::MODE_DELETION);

        $confirmedAt = Carbon::now()->subDays(45);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'moderator', 'email' => 'moderator@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'user5', 'email' => 'user5@machine.local', 'is_email_confirmed' => 1],
                ['id' => 6, 'username' => 'user6', 'email' => 'user6@machine.local', 'is_email_confirmed' => 1],
            ],
            'gdpr_erasure' => [
                ['id' => 1, 'user_id' => 5, 'status' => ErasureRequest::STATUS_USER_CONFIRMED, 'created_at' => $confirmedAt, 'user_confirmed_at' => $confirmedAt],
                ['id' => 2, 'user_id' => 6, 'status' => ErasureRequest::STATUS_USER_CONFIRMED, 'created_at' => $confirmedAt, 'user_confirmed_at' => $confirmedAt],
            ],
        ]);
    }

    private function runCommand(): void
    {
        $this->app()->getContainer()->call([new ProcessEraseRequests(), 'handle']);
    }

    private function staleSince(): Carbon
    {
        return Carbon::now()->subHours(ErasureRequest::STALE_PROCESSING_HOURS + 1);
    }

    private function moderatorChoseAnonymization(array $attributes = []): void
    {
        $this->app();

        ErasureRequest::query()->whereKey(1)->update($attributes + [
            'status' => ErasureRequest::STATUS_PROCESSING,
            'processed_by' => 3,
            'processed_mode' => ErasureRequest::MODE_ANONYMIZATION,
            'mode_chosen' => true,
            'processor_comment' => 'Keep the posts',
            'processing_started_at' => $this->staleSince(),
        ]);
    }

    private function eraseAsAdmin(int $userId, string $mode): int
    {
        return $this->send(
            $this->request('DELETE', "/api/users/$userId", ['authenticatedAs' => 1, 'json' => ['gdprMode' => $mode]])
        )->getStatusCode();
    }

    #[Test]
    public function a_moderators_decision_survives_failures_of_the_scheduled_task()
    {
        $this->moderatorChoseAnonymization();

        // Fails twice in this run: when queued again as stale, then as due.
        $this->runCommand();
        $this->runCommand();

        $request = ErasureRequest::findOrFail(1);
        $this->assertNotNull(User::find(5), 'Must not be deleted: the moderator chose anonymization.');
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $request->status);
        $this->assertEquals(2, $request->auto_attempts);

        FailingType::$failing = false;
        $this->runCommand();

        $request->refresh();
        $this->assertTrue(User::findOrFail(5)->anonymized);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSED, $request->status);
        $this->assertEquals(ErasureRequest::MODE_ANONYMIZATION, $request->processed_mode);
        $this->assertEquals(3, $request->processed_by);
        $this->assertEquals('Keep the posts', $request->processor_comment);
    }

    #[Test]
    public function the_default_action_applies_if_the_chosen_mode_is_no_longer_allowed()
    {
        $this->setting('flarum-gdpr.allow-anonymization', false);
        $this->moderatorChoseAnonymization(['status' => ErasureRequest::STATUS_USER_CONFIRMED, 'processing_started_at' => null]);
        FailingType::$failing = false;

        $this->runCommand();

        $this->assertNull(User::find(5));
        $this->assertNull(ErasureRequest::findOrFail(1)->processed_by);
    }

    #[Test]
    public function the_default_action_is_not_remembered_after_it_fails()
    {
        $this->runCommand();

        $request = ErasureRequest::findOrFail(1);
        $this->assertEquals(1, $request->auto_attempts);
        $this->assertNull($request->processed_mode);
        $this->assertNull($request->processor_comment);
    }

    #[Test]
    public function a_request_that_cannot_be_claimed_does_not_stop_the_others()
    {
        $this->app();

        $failed = false;
        $this->database()->beforeExecuting(function (string $query) use (&$failed): void {
            if (! $failed && str_starts_with($query, 'update') && str_contains($query, 'gdpr_erasure')) {
                $failed = true;

                throw new RuntimeException('Lock wait timeout exceeded');
            }
        });

        $this->runCommand();

        $this->assertTrue($failed);
        $this->assertEquals(0, ErasureRequest::findOrFail(1)->auto_attempts);
        $this->assertNull(User::find(6));
    }

    #[Test]
    public function a_request_confirmed_again_during_the_run_is_not_processed()
    {
        $this->app()->getContainer()->make('events')->listen(Erasing::class, function (): void {
            ErasureRequest::query()->whereKey(2)->update(['user_confirmed_at' => Carbon::now()]);
        });
        FailingType::$failing = false;

        $this->runCommand();

        $this->assertNull(User::find(5));
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, ErasureRequest::findOrFail(2)->status);
    }

    #[Test]
    public function a_stale_request_approved_again_during_the_run_is_not_released()
    {
        $this->moderatorChoseAnonymization();
        ErasureRequest::query()->whereKey(2)->update([
            'status' => ErasureRequest::STATUS_PROCESSING,
            'processed_by' => 3,
            'processed_mode' => ErasureRequest::MODE_ANONYMIZATION,
            'processing_started_at' => $this->staleSince(),
            'requeue_attempts' => ProcessEraseRequests::MAX_STALE_REQUEUES,
        ]);
        FailingType::$failing = false;

        $this->app()->getContainer()->make('events')->listen(Erasing::class, function (): void {
            ErasureRequest::query()->whereKey(2)->update(['processing_started_at' => Carbon::now()]);
        });

        $this->runCommand();

        $request = ErasureRequest::findOrFail(2);
        $this->assertEquals(ErasureRequest::STATUS_PROCESSING, $request->status);
        $this->assertEquals(0, $request->auto_attempts);
    }

    #[Test]
    public function an_admin_can_erase_a_user_whose_request_got_stuck()
    {
        $this->moderatorChoseAnonymization(['processing_started_at' => Carbon::now()->subHour()]);
        FailingType::$failing = false;

        $this->assertEquals(422, $this->eraseAsAdmin(5, ErasureRequest::MODE_DELETION));

        ErasureRequest::query()->whereKey(1)->update(['processing_started_at' => $this->staleSince()]);

        $this->assertEquals(204, $this->eraseAsAdmin(5, ErasureRequest::MODE_DELETION));
        $this->assertNull(User::find(5));
    }

    #[Test]
    public function a_failed_takeover_of_a_stuck_request_restores_it_as_confirmed()
    {
        $this->moderatorChoseAnonymization();

        $this->assertEquals(500, $this->eraseAsAdmin(5, ErasureRequest::MODE_DELETION));

        $request = ErasureRequest::findOrFail(1);
        $this->assertNotNull(User::find(5));
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $request->status);
        $this->assertEquals(ErasureRequest::MODE_ANONYMIZATION, $request->processed_mode);
        $this->assertTrue($request->mode_chosen);
        $this->assertEquals(3, $request->processed_by);
        $this->assertEquals('Keep the posts', $request->processor_comment);
    }

    #[Test]
    public function an_admin_can_erase_a_user_whose_earlier_erasure_by_an_admin_got_stuck()
    {
        $this->moderatorChoseAnonymization(['status' => ErasureRequest::STATUS_MANUAL, 'user_confirmed_at' => null]);
        FailingType::$failing = false;

        $this->assertEquals(204, $this->eraseAsAdmin(5, ErasureRequest::MODE_DELETION));
        $this->assertNull(User::find(5));
    }

    #[Test]
    #[TestWith([ErasureRequest::STATUS_PROCESSING])]
    #[TestWith([ErasureRequest::STATUS_MANUAL])]
    public function a_stuck_job_that_fails_after_a_takeover_does_not_release_it(string $status)
    {
        $this->moderatorChoseAnonymization(['status' => $status]);
        $stuckJob = new ErasureJob(ErasureRequest::findOrFail(1));

        ErasureRequest::query()->whereKey(1)->update([
            'status' => ErasureRequest::STATUS_MANUAL,
            'processing_started_at' => Carbon::now(),
        ]);

        $stuckJob->failed(new RuntimeException('Attempted too many times'));

        $this->assertEquals(ErasureRequest::STATUS_MANUAL, ErasureRequest::findOrFail(1)->status);
    }

    #[Test]
    public function a_decision_made_during_the_run_is_followed()
    {
        $this->app()->getContainer()->make('events')->listen(Erasing::class, function (): void {
            ErasureRequest::query()->whereKey(2)->update([
                'processed_by' => 3,
                'processed_mode' => ErasureRequest::MODE_ANONYMIZATION,
                'mode_chosen' => true,
            ]);
        });
        FailingType::$failing = false;

        $this->runCommand();

        $this->assertNull(User::find(5));
        $this->assertTrue(User::findOrFail(6)->anonymized);
    }

    #[Test]
    public function a_decision_survives_the_deletion_of_the_moderators_account()
    {
        $this->moderatorChoseAnonymization();
        User::findOrFail(3)->delete();
        $this->assertNull(ErasureRequest::findOrFail(1)->processed_by);

        $this->runCommand();
        FailingType::$failing = false;
        $this->runCommand();

        $this->assertTrue(User::findOrFail(5)->anonymized);
    }

    #[Test]
    public function a_mode_left_over_from_an_earlier_version_is_not_taken_for_a_decision()
    {
        $this->moderatorChoseAnonymization([
            'status' => ErasureRequest::STATUS_USER_CONFIRMED,
            'processing_started_at' => null,
            'mode_chosen' => false,
        ]);
        FailingType::$failing = false;

        $this->runCommand();

        $this->assertNull(User::find(5));
        $this->assertNull(ErasureRequest::findOrFail(1)->processed_by);
    }

    #[Test]
    #[TestWith([5, false])]
    #[TestWith([1, true])]
    public function only_those_who_process_erasures_see_the_decision(int $actorId, bool $visible)
    {
        $this->moderatorChoseAnonymization(['status' => ErasureRequest::STATUS_USER_CONFIRMED]);

        $response = $this->send(
            $this->request('GET', '/api/users/5', ['authenticatedAs' => $actorId])
                ->withQueryParams(['include' => 'erasureRequest.processedBy'])
        );
        $this->assertEquals(200, $response->getStatusCode());

        $request = Arr::first(
            json_decode($response->getBody()->getContents(), true)['included'],
            fn (array $resource): bool => $resource['type'] === 'user-erasure-requests'
        );

        $this->assertNotNull($request);
        $this->assertSame($visible, isset($request['attributes']['processorComment']));
        $this->assertSame($visible, isset($request['attributes']['processedMode']));
        $this->assertSame($visible, isset($request['attributes']['modeChosen']));
        $this->assertSame($visible, isset($request['relationships']['processedBy']));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function the_list_says_whether_and_by_whom_the_mode_was_chosen(bool $chosen)
    {
        $this->moderatorChoseAnonymization(['status' => ErasureRequest::STATUS_USER_CONFIRMED, 'mode_chosen' => $chosen]);

        $response = $this->send(
            $this->request('GET', '/api/user-erasure-requests', ['authenticatedAs' => 1])
        );
        $this->assertEquals(200, $response->getStatusCode());

        $json = json_decode($response->getBody()->getContents(), true);
        $request = Arr::first($json['data'], fn (array $resource): bool => $resource['id'] === '1');

        $this->assertSame($chosen, $request['attributes']['modeChosen']);
        $this->assertSame('3', $request['relationships']['processedBy']['data']['id']);
        $this->assertNotNull(Arr::first(
            $json['included'],
            fn (array $resource): bool => $resource['type'] === 'users' && $resource['id'] === '3'
        ));
    }

    #[Test]
    public function the_request_is_not_taken_for_the_moderators_own()
    {
        $this->moderatorChoseAnonymization(['status' => ErasureRequest::STATUS_USER_CONFIRMED]);

        $response = $this->send(
            $this->request('GET', '/api/users/5', ['authenticatedAs' => 1])
                ->withQueryParams(['include' => 'erasureRequest.processedBy'])
        );
        $this->assertEquals(200, $response->getStatusCode());

        $moderator = Arr::first(
            json_decode($response->getBody()->getContents(), true)['included'],
            fn (array $resource): bool => $resource['type'] === 'users' && $resource['id'] === '3'
        );

        $this->assertNotNull($moderator);
        $this->assertNull($moderator['relationships']['erasureRequest']['data'] ?? null);
    }

    #[Test]
    public function the_list_loads_the_groups_of_members_and_moderators_at_once()
    {
        $this->app();
        ErasureRequest::query()->delete();

        foreach (range(20, 31) as $id) {
            User::factory()->create(['id' => $id, 'username' => "user$id", 'email' => "user$id@machine.local"]);
        }
        foreach (range(20, 25) as $id) {
            ErasureRequest::query()->forceCreate([
                'user_id' => $id,
                'status' => ErasureRequest::STATUS_USER_CONFIRMED,
                'created_at' => Carbon::now(),
                'user_confirmed_at' => Carbon::now(),
                'processed_by' => $id + 6,
                'processed_mode' => ErasureRequest::MODE_ANONYMIZATION,
                'mode_chosen' => true,
            ]);
        }

        $groupQueries = 0;
        $this->database()->beforeExecuting(function (string $query) use (&$groupQueries): void {
            $groupQueries += str_contains($query, 'group_user') ? 1 : 0;
        });

        $response = $this->send(
            $this->request('GET', '/api/user-erasure-requests', ['authenticatedAs' => 1])
        );

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertCount(6, json_decode($response->getBody()->getContents(), true)['data']);
        // The actor's, the members' and the moderators'.
        $this->assertLessThanOrEqual(3, $groupQueries);
    }

    #[Test]
    public function the_previous_moderators_mode_is_not_used_when_none_is_sent()
    {
        $this->moderatorChoseAnonymization([
            'status' => ErasureRequest::STATUS_USER_CONFIRMED,
            'processed_mode' => ErasureRequest::MODE_DELETION,
        ]);
        FailingType::$failing = false;

        $response = $this->send(
            $this->request('PATCH', '/api/user-erasure-requests/1', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['attributes' => ['processorComment' => 'Please hurry']]],
            ])
        );

        $this->assertEquals(422, $response->getStatusCode(), (string) $response->getBody());
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, ErasureRequest::findOrFail(1)->status);

        $this->assertNotNull(User::find(5));
    }

    #[Test]
    public function a_second_release_leaves_a_newer_decision_alone()
    {
        $this->moderatorChoseAnonymization();
        $request = ErasureRequest::findOrFail(1);

        ErasureRequest::query()->whereKey(1)->update(['processing_started_at' => Carbon::now()]);

        $this->assertFalse($request->releaseProcessing());
        $this->assertEquals(ErasureRequest::STATUS_PROCESSING, ErasureRequest::findOrFail(1)->status);
    }

    #[Test]
    #[TestWith([3, true])]
    #[TestWith([null, false])]
    public function a_decision_queued_before_the_upgrade_is_kept_if_its_job_fails(?int $processedBy, bool $chosen)
    {
        $this->moderatorChoseAnonymization([
            'status' => ErasureRequest::STATUS_PROCESSED,
            'processed_by' => $processedBy,
            'processed_at' => Carbon::now(),
            'processing_started_at' => null,
            'mode_chosen' => false,
        ]);

        $job = new ErasureJob(ErasureRequest::findOrFail(1));
        (new ReflectionProperty(ErasureJob::class, 'claimedBeforeDispatch'))->setValue($job, false);
        $job->failed(new RuntimeException('Failed.'));

        $request = ErasureRequest::findOrFail(1);
        $this->assertEquals(ErasureRequest::STATUS_USER_CONFIRMED, $request->status);
        $this->assertSame($chosen, $request->mode_chosen);
    }

    #[Test]
    public function a_new_decision_does_not_keep_the_previous_moderators_comment()
    {
        $this->moderatorChoseAnonymization(['status' => ErasureRequest::STATUS_USER_CONFIRMED]);
        FailingType::$failing = false;

        $response = $this->send(
            $this->request('PATCH', '/api/user-erasure-requests/1', [
                'authenticatedAs' => 1,
                'json' => ['data' => ['attributes' => ['processedMode' => ErasureRequest::MODE_ANONYMIZATION]]],
            ])
        );

        $this->assertEquals(200, $response->getStatusCode());

        $request = ErasureRequest::findOrFail(1);
        $this->assertEquals(1, $request->processed_by);
        $this->assertNull($request->processor_comment);
    }
}

class FailingType extends Type
{
    public static bool $failing = true;

    public function export(): ?array
    {
        return null;
    }

    public function anonymize(): void
    {
        $this->delete();
    }

    public function delete(): void
    {
        if (self::$failing && $this->user->id === 5) {
            throw new RuntimeException('Failing on purpose.');
        }
    }
}
