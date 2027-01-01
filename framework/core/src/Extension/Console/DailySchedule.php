<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extension\Console;

use Illuminate\Console\Scheduling\Event;

class DailySchedule
{
    public function __construct(
        protected string $seed
    ) {
    }

    public function __invoke(Event $event): void
    {
        // Spread over the day, so forums don't all call the same service at once.
        $minute = crc32($this->seed) % (24 * 60);

        $event->dailyAt(sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60))
            ->withoutOverlapping();
    }
}
