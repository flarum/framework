<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\console;

use Flarum\Extend;
use Flarum\Foundation\Console\CacheClearCommand;
use Flarum\Foundation\Console\InfoCommand;
use Flarum\Testing\integration\ConsoleTestCase;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Test;

class ReadOnlyScheduleTest extends ConsoleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config('queue', ['driver' => 'database']);

        $this->extend(
            (new Extend\Console())
                ->schedule(InfoCommand::class, fn (Event $event) => $event->everyMinute())
                ->schedule(CacheClearCommand::class, fn (Event $event) => $event->everyMinute()),
            (new Extend\ReadOnlyMode())->runScheduledCommand(CacheClearCommand::class)
        );
    }

    /**
     * @return string[]
     */
    private function dueCommands(): array
    {
        $container = $this->app()->getContainer();

        return $container->make(Schedule::class)->dueEvents($container)->map(fn (Event $event) => (string) $event->command)->values()->all();
    }

    private function due(string $name): bool
    {
        foreach ($this->dueCommands() as $command) {
            if (str_contains($command, $name)) {
                return true;
            }
        }

        return false;
    }

    #[Test]
    public function scheduled_tasks_run_when_read_only_mode_is_off(): void
    {
        $this->assertTrue($this->due('info'));
        $this->assertTrue($this->due('queue:work'));
    }

    #[Test]
    public function read_only_mode_pauses_scheduled_tasks(): void
    {
        $this->setting('maintenance_mode', 'read_only');

        $this->assertFalse($this->due('info'));
    }

    #[Test]
    public function the_database_queue_worker_keeps_running(): void
    {
        $this->setting('maintenance_mode', 'read_only');

        $this->assertTrue($this->due('queue:work'));
    }

    #[Test]
    public function an_extension_can_keep_its_task_running(): void
    {
        $this->setting('maintenance_mode', 'read_only');

        $this->assertTrue($this->due('cache:clear'));
    }
}
