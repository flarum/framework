<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\scheduler;

use Flarum\Extend;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\Test;

class SchedulerTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->prepareDatabase([
            'users' => [
                $this->normalUser(),
            ],
        ]);
    }

    #[Test]
    public function non_admin_cannot_list_or_update_scheduled_tasks(): void
    {
        $listResponse = $this->send(
            $this->request('GET', '/api/scheduler', ['authenticatedAs' => 2])
        );
        $this->assertEquals(403, $listResponse->getStatusCode());

        $updateResponse = $this->send(
            $this->request('PATCH', '/api/scheduler/tasks', [
                'authenticatedAs' => 2,
                'json' => ['id' => 'cache:clear', 'expression' => '0 3 * * *'],
            ])
        );
        $this->assertEquals(403, $updateResponse->getStatusCode());
    }

    #[Test]
    public function admin_can_list_override_and_reset_scheduled_tasks(): void
    {
        $this->extend(
            (new Extend\Console())
                ->schedule('cache:clear', function (Event $event) {
                    $event->daily()->withoutOverlapping();
                })
        );

        $listResponse = $this->send(
            $this->request('GET', '/api/scheduler', ['authenticatedAs' => 1])
        );
        $this->assertEquals(200, $listResponse->getStatusCode());

        $payload = json_decode((string) $listResponse->getBody(), true);
        $tasks = $payload['data'];
        $task = Arr::first($tasks, fn (array $item) => $item['id'] === 'cache:clear');

        $this->assertContains('UTC', $payload['meta']['timezones'] ?? []);
        $this->assertNotNull($task);
        $this->assertEquals('0 0 * * *', $task['expression']);
        $this->assertEquals('UTC', $task['timezone']);
        $this->assertFalse($task['overridden']);
        $this->assertTrue($task['overridable']);

        $updateResponse = $this->send(
            $this->request('PATCH', '/api/scheduler/tasks', [
                'authenticatedAs' => 1,
                'json' => [
                    'id' => 'cache:clear',
                    'expression' => '30 2 * * *',
                    'timezone' => 'Asia/Singapore',
                ],
            ])
        );
        $this->assertEquals(200, $updateResponse->getStatusCode());

        $updatedTasks = json_decode((string) $updateResponse->getBody(), true)['data'];
        $updated = Arr::first($updatedTasks, fn (array $item) => $item['id'] === 'cache:clear');

        $this->assertEquals('30 2 * * *', $updated['expression']);
        $this->assertEquals('0 0 * * *', $updated['defaultExpression']);
        $this->assertEquals('Asia/Singapore', $updated['timezone']);
        $this->assertTrue($updated['overridden']);

        /** @var Schedule $schedule */
        $schedule = $this->app()->getContainer()->make(Schedule::class);
        $event = Arr::first($schedule->events(), fn (Event $e) => str_contains($e->command, 'cache:clear'));
        $this->assertEquals('30 2 * * *', $event->expression);
        $this->assertEquals('Asia/Singapore', (string) $event->timezone);

        $resetResponse = $this->send(
            $this->request('PATCH', '/api/scheduler/tasks', [
                'authenticatedAs' => 1,
                'json' => [
                    'id' => 'cache:clear',
                    'reset' => true,
                ],
            ])
        );
        $this->assertEquals(200, $resetResponse->getStatusCode());

        $resetTasks = json_decode((string) $resetResponse->getBody(), true)['data'];
        $resetTask = Arr::first($resetTasks, fn (array $item) => $item['id'] === 'cache:clear');

        $this->assertEquals('0 0 * * *', $resetTask['expression']);
        $this->assertEquals('UTC', $resetTask['timezone']);
        $this->assertFalse($resetTask['overridden']);
    }

    #[Test]
    public function global_scheduler_timezone_setting_applies_to_tasks_without_explicit_timezone(): void
    {
        $this->extend(
            (new Extend\Console())
                ->schedule('cache:clear', function (Event $event) {
                    $event->daily();
                })
        );

        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'scheduler.timezone' => 'America/New_York',
                ],
            ])
        );
        $this->assertEquals(204, $response->getStatusCode());

        $listResponse = $this->send(
            $this->request('GET', '/api/scheduler', ['authenticatedAs' => 1])
        );
        $tasks = json_decode((string) $listResponse->getBody(), true)['data'];
        $task = Arr::first($tasks, fn (array $item) => $item['id'] === 'cache:clear');

        $this->assertEquals('America/New_York', $task['timezone']);
        $this->assertFalse($task['overridden']);

        $deleteResponse = $this->send(
            $this->request('DELETE', '/api/settings', [
                'authenticatedAs' => 1,
                'json' => [
                    'keys' => ['scheduler.timezone'],
                ],
            ])
        );
        $this->assertEquals(204, $deleteResponse->getStatusCode());

        $afterReset = $this->send(
            $this->request('GET', '/api/scheduler', ['authenticatedAs' => 1])
        );
        $resetTasks = json_decode((string) $afterReset->getBody(), true)['data'];
        $resetTask = Arr::first($resetTasks, fn (array $item) => $item['id'] === 'cache:clear');
        $this->assertEquals('UTC', $resetTask['timezone']);
    }

    #[Test]
    public function updating_only_timezone_does_not_store_redundant_expression_override(): void
    {
        $this->extend(
            (new Extend\Console())
                ->schedule('cache:clear', function (Event $event) {
                    $event->daily();
                })
        );

        $response = $this->send(
            $this->request('PATCH', '/api/scheduler/tasks', [
                'authenticatedAs' => 1,
                'json' => [
                    'id' => 'cache:clear',
                    'expression' => '0 0 * * *',
                    'timezone' => 'Asia/Singapore',
                ],
            ])
        );
        $this->assertEquals(200, $response->getStatusCode());

        $overrides = json_decode(
            (string) $this->app()->getContainer()->make('flarum.settings')->get('scheduler.overrides'),
            true
        );

        $this->assertEquals(['timezone' => 'Asia/Singapore'], $overrides['cache:clear']);
    }

    #[Test]
    public function overriding_sub_minute_task_clears_and_restores_repeat_seconds(): void
    {
        $this->extend(
            (new Extend\Console())
                ->schedule('cache:clear', function (Event $event) {
                    $event->everyTenSeconds();
                })
        );

        $this->send(
            $this->request('PATCH', '/api/scheduler/tasks', [
                'authenticatedAs' => 1,
                'json' => [
                    'id' => 'cache:clear',
                    'expression' => '0 0 * * *',
                ],
            ])
        );

        /** @var Schedule $schedule */
        $schedule = $this->app()->getContainer()->make(Schedule::class);
        $event = Arr::first($schedule->events(), fn (Event $e) => str_contains($e->command, 'cache:clear'));
        $this->assertNull($event->repeatSeconds);

        $this->send(
            $this->request('PATCH', '/api/scheduler/tasks', [
                'authenticatedAs' => 1,
                'json' => [
                    'id' => 'cache:clear',
                    'reset' => true,
                ],
            ])
        );

        $this->assertSame(10, $event->repeatSeconds);
    }

    #[Test]
    public function single_command_with_args_keeps_plain_id_while_duplicates_disambiguate(): void
    {
        $this->extend(
            (new Extend\Console())
                ->schedule('cache:clear', function (Event $event) {
                    $event->daily();
                }, ['--quiet'])
                ->schedule('info', function (Event $event) {
                    $event->daily();
                }, ['--a'])
                ->schedule('info', function (Event $event) {
                    $event->hourly();
                }, ['--b'])
        );

        $response = $this->send(
            $this->request('GET', '/api/scheduler', ['authenticatedAs' => 1])
        );
        $tasks = json_decode((string) $response->getBody(), true)['data'];

        $cacheTask = Arr::first($tasks, fn (array $item) => $item['command'] === 'cache:clear');
        $this->assertSame('cache:clear', $cacheTask['id']);

        $infoTasks = array_values(array_filter($tasks, fn (array $item) => $item['command'] === 'info'));
        $this->assertCount(2, $infoTasks);
        $this->assertNotSame($infoTasks[0]['id'], $infoTasks[1]['id']);
        $this->assertStringStartsWith('info:', $infoTasks[0]['id']);
        $this->assertStringStartsWith('info:', $infoTasks[1]['id']);
    }

    #[Test]
    public function invalid_cron_or_timezone_is_rejected(): void
    {
        $this->extend(
            (new Extend\Console())
                ->schedule('cache:clear', function (Event $event) {
                    $event->daily();
                })
        );

        $badCron = $this->send(
            $this->request('PATCH', '/api/scheduler/tasks', [
                'authenticatedAs' => 1,
                'json' => [
                    'id' => 'cache:clear',
                    'expression' => 'not a cron',
                ],
            ])
        );
        $this->assertEquals(422, $badCron->getStatusCode());

        $badTimezone = $this->send(
            $this->request('PATCH', '/api/scheduler/tasks', [
                'authenticatedAs' => 1,
                'json' => [
                    'id' => 'cache:clear',
                    'timezone' => 'Mars/Olympus_Mons',
                ],
            ])
        );
        $this->assertEquals(422, $badTimezone->getStatusCode());
    }
}
