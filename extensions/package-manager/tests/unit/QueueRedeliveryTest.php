<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StepJob;
use Flarum\ExtensionManager\Run\StepRunner;
use Flarum\ExtensionManager\Run\Steps;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Container\Container;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use PHPUnit\Framework\TestCase;

/**
 * A queue worker that dies mid-swap (out of memory, a restart, the timeout):
 * Laravel's Worker fails the redelivered job, and StepJob::failed() saves the
 * run as FAILED with the guard still up, going forward. SwapTest covers what
 * the next request must then do with that run.
 */
class QueueRedeliveryTest extends TestCase
{
    public function test_a_job_redelivered_after_its_worker_died_mid_swap_leaves_the_run_failed_guard_up(): void
    {
        $dir = sys_get_temp_dir().'/mw-queue-'.bin2hex(random_bytes(4));
        mkdir("$dir/vendor", 0775, true);
        $store = new RunStore(EnglishTranslator::make(), "$dir/storage/extension-manager/runs");
        $store->save(Run::start('r1', time())->enteredPhase('apply', time())->withItems([ComposerSteps::SWAP], time()));
        Swapping::begin(EnglishTranslator::make(), "$dir/vendor", "$dir/storage", 'r1');

        $previous = Container::getInstance();
        $c = new Container();
        Container::setInstance($c);
        $c->instance(\Illuminate\Contracts\Container\Container::class, $c);
        $c->instance(RunStore::class, $store);
        $c->instance(TranslatorInterface::class, EnglishTranslator::make());
        $c->instance(StepRunner::class, new StepRunner(EnglishTranslator::make(), $store, $this->createStub(Steps::class), fn () => time()));
        $c->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $this->createStub(\Illuminate\Contracts\Bus\Dispatcher::class));
        $events = new \Illuminate\Events\Dispatcher($c);
        $c->instance('events', $events);
        $c->instance(\Illuminate\Contracts\Events\Dispatcher::class, $events);

        // The second delivery of the job whose worker died during the swap.
        $job = new class($c, serialize(new StepJob('r1'))) extends Job implements \Illuminate\Contracts\Queue\Job {
            public function __construct($container, private string $command)
            {
                $this->container = $container;
            }

            public function getJobId()
            {
                return '1';
            }

            public function getRawBody()
            {
                return (string) json_encode(['uuid' => 'u', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'maxTries' => 1,
                    'data' => ['commandName' => StepJob::class, 'command' => $this->command]]);
            }

            public function attempts()
            {
                return 2;
            }
        };

        $worker = new Worker(
            $this->createStub(\Illuminate\Queue\QueueManager::class),
            $events,
            $this->createStub(\Illuminate\Contracts\Debug\ExceptionHandler::class),
            fn () => false
        );

        try {
            $worker->process('database', $job, new WorkerOptions(maxTries: 1));
        } catch (MaxAttemptsExceededException) {
        } finally {
            Container::setInstance($previous);
        }

        $run = $store->load('r1');
        $marker = Swapping::read("$dir/vendor");
        exec('rm -rf '.escapeshellarg($dir));

        $this->assertSame(Run::FAILED, $run?->state);
        $this->assertNotNull($marker);
    }
}
