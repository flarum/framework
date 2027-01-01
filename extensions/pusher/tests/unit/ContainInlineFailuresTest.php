<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Pusher\Tests\unit;

use Flarum\Pusher\Middleware\ContainInlineFailures;
use Flarum\Pusher\PushJob;
use Flarum\Testing\unit\TestCase;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Queue\Jobs\SyncJob;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\Test;
use Pusher\ApiErrorException;

class ContainInlineFailuresTest extends TestCase
{
    /**
     * Releases of the SDK before 7.3 drop the connection failure and leave only
     * its message.
     */
    #[Test]
    public function a_lost_connection_is_recognised_without_its_cause(): void
    {
        $log = new TestHandler();
        $middleware = new ContainInlineFailures(new Repository(new ArrayStore()), new Logger('flarum', [$log]));

        $job = new class extends PushJob {
        };
        $job->setJob(new SyncJob(new Container(), '{}', 'sync', 'sync'));

        $attempts = 0;
        $push = function () use (&$attempts): void {
            $attempts++;

            throw new ApiErrorException('cURL error 28: Operation timed out for https://pusher.test/apps/1/events?auth_signature=abc', 0);
        };

        $middleware->handle($job, $push);
        $middleware->handle($job, $push);

        $this->assertSame(1, $attempts);
        $this->assertCount(1, $log->getRecords());
        $this->assertStringNotContainsString('auth_signature', $log->getRecords()[0]->message);
    }
}
