<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Tests\unit\Push;

use Carbon\Carbon;
use Closure;
use Fiber;
use Flarum\Discussion\Discussion;
use Flarum\Messages\DialogMessage;
use Flarum\Realtime\Push\Jobs\Job;
use Flarum\Realtime\Push\Jobs\SendDialogMessageJob;
use Flarum\Realtime\Push\Jobs\SendGeneratedPayloadJob;
use Flarum\Realtime\Push\Jobs\SendTriggerJob;
use Flarum\Testing\unit\TestCase;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class OverlapLockTest extends TestCase
{
    private Container $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();

        $container = new Container();
        $container->instance(Cache::class, new Repository(new ArrayStore()));
        Container::setInstance($container);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Container::setInstance($this->previousContainer);

        parent::tearDown();
    }

    public static function jobs(): array
    {
        return [
            'trigger' => [fn (): Job => new SendTriggerJob('renamed', (new Discussion())->forceFill(['id' => 7]))],
            'payload' => [fn (): Job => new SendGeneratedPayloadJob('renamed', (new Discussion())->forceFill(['id' => 7]))],
            'dialog message' => [fn (): Job => new SendDialogMessageJob('created', (new DialogMessage())->forceFill(['id' => 7]))],
        ];
    }

    /**
     * @param Closure(): Job $job
     */
    #[Test]
    #[DataProvider('jobs')]
    public function a_killed_worker_does_not_hold_back_later_pushes_for_good(Closure $job): void
    {
        $job = $job();
        $runs = 0;

        // A killed worker never gets to release the lock.
        $killed = new Fiber(fn () => $this->runThroughLock($job, fn () => Fiber::suspend()));
        $killed->start();

        $this->runThroughLock($job, function () use (&$runs): void {
            $runs++;
        });
        $this->assertSame(0, $runs, 'The same push ran twice at once.');

        Carbon::setTestNow(Carbon::now()->addMinutes(6));

        $this->runThroughLock($job, function () use (&$runs): void {
            $runs++;
        });
        $this->assertSame(1, $runs, 'The push was dropped.');
    }

    private function runThroughLock(Job $job, Closure $next): void
    {
        $lock = $job->middleware()[0];

        $this->assertInstanceOf(WithoutOverlapping::class, $lock);

        $lock->handle($job, $next);
    }
}
