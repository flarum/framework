<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Console;

use Flarum\Foundation\Config;
use Flarum\Foundation\MaintenanceMode;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule as LaravelSchedule;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Collection;

class Schedule extends LaravelSchedule
{
    /**
     * @var Event[]
     */
    protected array $runWhileReadOnly = [];

    /**
     * Read-only mode pauses scheduled tasks, as they mostly write, except these.
     */
    public function runWhileReadOnly(Event $event): Event
    {
        $this->runWhileReadOnly[] = $event;

        return $event;
    }

    public function dueEvents($app)
    {
        $readOnly = $app->make(MaintenanceMode::class)->inReadOnlyMode();

        /** @phpstan-ignore-next-line */
        return (new Collection($this->events))->filter->isDue(new class($app) {
            protected Config $config;

            public function __construct(Container $app)
            {
                $this->config = $app->make(Config::class);
            }

            public function isDownForMaintenance(): bool
            {
                return $this->config->inHighMaintenanceMode();
            }

            public function environment(): string
            {
                return '';
            }
        })->reject(fn (Event $event) => $readOnly && ! in_array($event, $this->runWhileReadOnly, true));
    }
}
