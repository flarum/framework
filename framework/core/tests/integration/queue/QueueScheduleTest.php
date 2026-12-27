<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\queue;

use Flarum\Queue\Console\DatabaseWorkerArgs;
use Flarum\Testing\integration\ConsoleTestCase;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Stringable;

class QueueScheduleTest extends ConsoleTestCase
{
    #[Test]
    public function it_does_not_schedule_queue_worker_for_sync_driver()
    {
        $this->app();

        $output = $this->runCommand(['command' => 'schedule:list']);

        $this->assertStringNotContainsString('queue:work', $output);
    }

    #[Test]
    public function it_schedules_queue_worker_for_database_driver()
    {
        $this->config('queue', ['driver' => 'database']);

        $this->app();

        $output = $this->runCommand(['command' => 'schedule:list']);

        $this->assertStringContainsString('queue:work', $output);
        // The schedule output shows the cron expression instead of "Every minute"
        $this->assertStringContainsString('* * * * *', $output);
    }

    #[Test]
    public function it_includes_worker_args_in_scheduled_command()
    {
        $this->config('queue', ['driver' => 'database']);

        $this->app();

        // Set some queue settings
        $settings = $this->app()->getContainer()->make('flarum.settings');
        $settings->set('database-queue.retries', '5');
        $settings->set('database-queue.memory', '256');

        $output = $this->runCommand(['command' => 'schedule:list']);

        // The schedule:list command should show the command with its arguments
        $this->assertStringContainsString('queue:work', $output);
    }

    protected function worker(): Event
    {
        $events = array_values(array_filter(
            $this->app()->getContainer()->make(Schedule::class)->events(),
            fn (Event $event): bool => str_contains($event->command ?? '', 'queue:work')
        ));

        $this->assertCount(1, $events);

        return $events[0];
    }

    #[Test]
    public function the_scheduled_worker_runs_alone_in_the_foreground()
    {
        $this->config('queue', ['driver' => 'database']);

        $worker = $this->worker();

        $this->assertTrue($worker->withoutOverlapping, 'A run that outlasts its minute must not get a second worker beside it.');
        $this->assertFalse($worker->runInBackground, 'A one-shot cron container or systemd service would kill a background worker.');
        $this->assertSame($this->app()->getContainer()->make(DatabaseWorkerArgs::class)->lockMinutes(), $worker->expiresAt);
    }

    #[Test]
    public function the_worker_lock_name_does_not_depend_on_queue_settings()
    {
        $this->config('queue', ['driver' => 'database']);
        $this->setting('database-queue.timeout', '120');

        $this->assertSame('flarum-database-queue-worker', $this->worker()->mutexName());
    }

    #[Test]
    public function schedule_finish_releases_the_worker_lock()
    {
        $this->config('queue', ['driver' => 'database']);

        $worker = $this->worker();
        $worker->mutex->create($worker);

        $this->assertTrue($worker->mutex->exists($worker));

        $this->runCommand(['command' => 'schedule:finish', 'id' => $worker->mutexName(), 'code' => '0']);

        $this->assertFalse($worker->mutex->exists($worker));
    }

    #[Test]
    public function a_background_run_that_fails_is_logged()
    {
        $this->config('queue', ['driver' => 'database']);

        $logger = new class extends AbstractLogger {
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message];
            }
        };

        $this->app()->getContainer()->instance(LoggerInterface::class, $logger);
        $worker = $this->worker();

        $this->runCommand(['command' => 'schedule:finish', 'id' => $worker->mutexName(), 'code' => '0']);
        $this->assertSame([], $logger->records);

        $worker->mutex->create($worker);
        $this->runCommand(['command' => 'schedule:finish', 'id' => $worker->mutexName(), 'code' => '12']);

        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0][0]);
        $this->assertStringContainsString('queue:work', $logger->records[0][1]);
        $this->assertStringContainsString('exited with code 12', $logger->records[0][1]);
        $this->assertFalse($worker->mutex->exists($worker));
    }

    #[Test]
    public function schedule_finish_is_registered_so_background_tasks_release_their_lock()
    {
        $this->app();

        // Laravel hides it from `list`.
        $output = $this->runCommand(['command' => 'help', 'command_name' => 'schedule:finish']);

        $this->assertStringContainsString('schedule:finish <id> [<code>]', $output);
    }
}
