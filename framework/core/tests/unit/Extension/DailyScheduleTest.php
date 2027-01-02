<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\unit\Extension;

use Flarum\Extension\Console\DailySchedule;
use Flarum\Testing\unit\TestCase;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use PHPUnit\Framework\Attributes\Test;

class DailyScheduleTest extends TestCase
{
    private function schedule(string $seed): Event
    {
        $event = new Event($this->createStub(EventMutex::class), 'php flarum extensions:sync-advisories');

        (new DailySchedule($seed))($event);

        return $event;
    }

    #[Test]
    public function each_forum_runs_it_once_a_day_at_a_time_of_its_own(): void
    {
        $event = $this->schedule('https://discuss.flarum.org');

        $this->assertMatchesRegularExpression('/^\d{1,2} \d{1,2} \* \* \*$/', $event->expression);
        $this->assertSame($event->expression, $this->schedule('https://discuss.flarum.org')->expression);
        $this->assertNotSame($event->expression, $this->schedule('https://example.com')->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
