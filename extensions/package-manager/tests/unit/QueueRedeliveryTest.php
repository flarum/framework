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
 * Laravel's Worker fails the redelivered job, whenever that is. It fails the run
 * only when nothing else has it in hand.
 */
final class QueueRedeliveryTest extends TestCase
{
    public function test_a_job_redelivered_after_its_worker_died_mid_swap_leaves_the_run_to_recovery(): void
    {
        $dir = sys_get_temp_dir().'/mw-queue-'.bin2hex(random_bytes(4));
        mkdir("$dir/vendor", 0775, true);
        $store = new RunStore(EnglishTranslator::make(), "$dir/storage/extension-manager/runs", "$dir/vendor");
        $store->save(Run::start('r1', time())->enteredPhase('apply', time())->withItems([ComposerSteps::SWAP], time()));
        Swapping::begin(EnglishTranslator::make(), "$dir/vendor", "$dir/storage", 'r1');

        $previous = Container::getInstance();
        $c = new Container();
        Container::setInstance($c);
        $c->instance(\Illuminate\Contracts\Container\Container::class, $c);
        $c->instance(RunStore::class, $store);
        $c->instance(TranslatorInterface::class, EnglishTranslator::make());
        $c->instance(StepRunner::class, new StepRunner(EnglishTranslator::make(), $store, $this->createStub(Steps::class), fn (): int => time()));
        $c->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $this->createStub(\Illuminate\Contracts\Bus\Dispatcher::class));
        $events = new \Illuminate\Events\Dispatcher($c);
        $c->instance('events', $events);
        $c->instance(\Illuminate\Contracts\Events\Dispatcher::class, $events);

        // The second delivery of the job whose worker died during the swap.
        $job = new class($c, serialize(new StepJob('r1'))) extends Job implements \Illuminate\Contracts\Queue\Job {
            public function __construct($container, private readonly string $command)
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
            fn (): bool => false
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

        $this->assertSame(Run::RUNNING, $run?->state, 'a late failure marked a run whose files the next request settles');
        $this->assertNotNull($marker);
    }

    /** The queue hands a job out again while its first worker is still on a step longer than its retry_after. */
    public function test_a_redelivered_job_never_fails_a_run_another_driver_holds(): void
    {
        $this->inPlan(function (RunStore $store, StepRunner $runner, string $locks): void {
            // Another process: a lock of this one's own would be its own step, interrupted.
            $holder = proc_open([PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "held"; fgets(STDIN);', "$locks/r1.lock"], [['pipe', 'r'], ['pipe', 'w']], $pipes);
            $this->assertSame('held', fread($pipes[1], 4));

            $runner->workerStopped('r1', new \RuntimeException('attempted too many times'));
            fclose($pipes[0]);
            proc_close($holder);

            $this->assertSame(Run::RUNNING, $store->load('r1')?->state);
        });
    }

    public function test_a_dead_worker_before_any_file_moved_fails_the_run(): void
    {
        $this->inPlan(function (RunStore $store, StepRunner $runner): void {
            $runner->workerStopped('r1', new \RuntimeException('out of memory'));

            $this->assertSame(Run::FAILED, $store->load('r1')?->state);
            $this->assertStringContainsString('out of memory', (string) $store->load('r1')?->error);
        });
    }

    /** Laravel's timeout fails the job from a signal handler, inside the step that holds the lock, and then exits. */
    public function test_a_step_that_times_out_fails_its_own_run(): void
    {
        $this->inPlan(function (RunStore $store, StepRunner $runner): void {
            $runner->whileHolding('r1', 'busy', fn () => $runner->workerStopped('r1', new \RuntimeException('timed out')));

            $this->assertSame(Run::FAILED, $store->load('r1')?->state);
        });
    }

    private function inPlan(\Closure $test): void
    {
        $dir = sys_get_temp_dir().'/mw-queue-'.bin2hex(random_bytes(4));
        mkdir("$dir/locks", 0775, true);
        mkdir("$dir/vendor", 0775, true);
        $store = new RunStore(EnglishTranslator::make(), "$dir/runs", "$dir/vendor");
        $store->save(Run::start('r1', time()));

        try {
            $test($store, new StepRunner(EnglishTranslator::make(), $store, $this->createStub(Steps::class), fn (): int => time(), "$dir/locks"), "$dir/locks");
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }
    }
}
