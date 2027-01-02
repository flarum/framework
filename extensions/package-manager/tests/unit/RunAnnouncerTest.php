<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Tests\Unit;

use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Event\RunEvent;
use Flarum\ExtensionManager\Event\RunFailed;
use Flarum\ExtensionManager\Event\RunFinished;
use Flarum\ExtensionManager\Event\RunRolledBack;
use Flarum\ExtensionManager\Event\RunStarted;
use Flarum\ExtensionManager\Event\RunStopped;
use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Host\HostChecks;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunActors;
use Flarum\ExtensionManager\Run\RunAnnouncer;
use Flarum\ExtensionManager\Run\RunLock;
use Flarum\ExtensionManager\Run\RunStarter;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StartLock;
use Flarum\ExtensionManager\Run\StepRunner;
use Flarum\ExtensionManager\Run\Steps;
use Flarum\ExtensionManager\Run\Stopping;
use Flarum\ExtensionManager\Run\SwapRecord;
use Flarum\ExtensionManager\Testing\EnglishTranslator;
use Flarum\Foundation\Paths;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

class RunAnnouncerTest extends TestCase
{
    private string $dir;

    /** @var list<RunEvent> */
    private array $heard = [];

    /** @var list<string> */
    private array $logged = [];

    private Dispatcher $events;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/em-announce-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0775, true);
        $this->events = new Dispatcher();

        foreach ([RunStarted::class, RunFinished::class, RunFailed::class, RunStopped::class, RunRolledBack::class] as $event) {
            $this->events->listen($event, function (RunEvent $event): void {
                $this->heard[] = $event;
            });
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->dir);
    }

    public function test_a_start_is_announced_there_and_then_with_what_was_asked_for(): void
    {
        $run = $this->starter()->start(['acme/one', 'acme/two'], 'install');

        $this->assertHeard([RunStarted::class]);
        $this->assertSame($run->id, $this->heard[0]->run->id);
        $this->assertSame('install', $this->heard[0]->mode);
        $this->assertSame(['acme/one', 'acme/two'], $this->heard[0]->packages);
        $this->assertSame([], $this->heard[0]->changes);
        $this->assertNull($this->heard[0]->actor);
        $this->assertTrue($this->heard[0]->fromConsole);
    }

    public function test_a_refused_start_is_not_announced(): void
    {
        $this->starter()->start(['acme/one']);

        try {
            $this->starter()->start(['acme/two']);
            $this->fail('A second run was started.');
        } catch (RefusedException) {
        }

        $this->assertHeard([RunStarted::class]);
    }

    /** The process that ends it may have the replaced code loaded, or no Flarum: saving says nothing. */
    public function test_an_end_waits_for_the_next_process_and_is_announced_once(): void
    {
        $this->store()->save($this->running()->finished(time(), 'done'));
        $this->assertHeard([]);

        $this->announcer()->announceEnded();
        $this->announcer()->announceEnded();

        $this->assertHeard([RunFinished::class]);
        $this->assertSame([], glob($this->store()->dir().'/ended*'));
    }

    public function test_one_request_of_several_gets_to_announce_it(): void
    {
        $this->store()->save($this->running()->finished(time(), 'done'));

        $taken = array_filter([$this->store()->takeEnded(), $this->store()->takeEnded()]);

        $this->assertCount(1, $taken);
    }

    /** A stop is recorded twice when the manifests could not be put back. */
    public function test_an_end_that_is_only_reworded_is_not_a_second_one(): void
    {
        $failed = $this->running()->failed('it stopped', 'plan', time(), 'failed');
        $this->store()->save($failed);
        $this->announcer()->announceEnded();
        $this->store()->save($failed);
        $this->announcer()->announceEnded();

        $this->assertHeard([RunFailed::class]);
    }

    public function test_a_failure_and_the_retry_that_finished_are_both_announced(): void
    {
        $this->store()->save($this->running()->enteredPhase('finalise', time())->failed('no', 'finalise → assets', time(), 'failed'));
        $run = $this->starter()->retryFinishing($this->store()->latest(), 'again');
        $this->store()->save($run->finished(time(), 'done'));
        $this->announcer()->announceEnded();

        $this->assertHeard([RunFailed::class, RunFinished::class]);
    }

    public function test_the_end_of_one_run_is_announced_before_the_next_one_starts(): void
    {
        $this->store()->save($this->running()->finished(time() - 5, 'done'));
        $this->starter()->start(['acme/two']);

        $this->assertHeard([RunFinished::class, RunStarted::class]);
    }

    /** The marker is written before the record: a process that died in between ended nothing. */
    public function test_an_end_that_was_never_recorded_is_not_announced(): void
    {
        $run = $this->running();
        file_put_contents($this->store()->dir().'/ended', json_encode(['id' => $run->id, 'state' => Run::DONE]));
        $this->announcer()->announceEnded();
        $this->assertHeard([]);

        $this->store()->save($run->finished(time(), 'done'));
        $this->announcer()->announceEnded();
        $this->assertHeard([RunFinished::class]);
    }

    /** Otherwise every request from then on would look for that run. */
    public function test_an_end_whose_record_is_gone_is_forgotten(): void
    {
        $run = $this->running();
        $this->store()->save($run->finished(time(), 'done'));
        unlink($this->store()->dir().'/'.$run->id.'.json');
        $this->announcer()->announceEnded();

        $this->assertHeard([]);
        $this->assertNull(RunStore::ended($this->store()->dir()));
    }

    /** A request that undoes a run was booted before that, and must leave the undo to another. */
    public function test_a_process_can_ask_for_the_end_it_saw_only(): void
    {
        $run = $this->running()->finished(time(), 'done');
        $this->store()->save($run);
        $seen = RunStore::ended($this->store()->dir());
        $this->announcer()->announceEnded($seen);
        $this->store()->save($run->rolledBack(time(), 'undone'));

        $this->announcer()->announceEnded($seen);
        $this->assertHeard([RunFinished::class]);

        $this->announcer()->announceEnded();
        $this->assertHeard([RunFinished::class, RunRolledBack::class]);
    }

    /** Between reading the marker and taking it, another request announced that end and undid the run. */
    public function test_an_end_that_replaced_the_one_it_saw_is_left_for_another(): void
    {
        $run = $this->running()->finished(time(), 'done');
        $this->store()->save($run);
        $undo = fn () => $this->store()->save($run->rolledBack(time(), 'undone'));

        $slow = new class(EnglishTranslator::make(), $this->store()->dir(), $undo) extends RunStore {
            public function __construct(TranslatorInterface $translator, string $dir, private ?\Closure $meanwhile)
            {
                parent::__construct($translator, $dir);
            }

            protected function markedRun(string $mark): ?Run
            {
                $run = parent::markedRun($mark);
                [$meanwhile, $this->meanwhile] = [$this->meanwhile, null];
                $meanwhile === null || $meanwhile();

                return $run;
            }
        };

        $this->assertNull($slow->takeEnded(RunStore::ended($slow->dir())));
        $this->announcer()->announceEnded();
        $this->assertHeard([RunRolledBack::class]);
    }

    /** A retry can fail as the run did before: the same words, and another end. */
    public function test_two_ends_alike_are_told_apart(): void
    {
        $failed = $this->running()->enteredPhase('finalise', time())->failed('no', 'finalise → assets', time(), 'failed');
        $this->store()->save($failed);
        $seen = RunStore::ended($this->store()->dir());
        $retried = $this->starter()->retryFinishing($failed, 'again');
        $this->store()->save($retried->failed('no', 'finalise → assets', time(), 'failed'));

        $this->assertNull($this->store()->takeEnded($seen));
        $this->assertNotNull($this->store()->takeEnded());
    }

    /** A run putting itself back is recorded before it knows which step to blame. */
    public function test_an_end_is_not_announced_while_its_driver_is_at_work(): void
    {
        $run = $this->running();
        $lock = new RunLock(EnglishTranslator::make(), StorageDir::of($this->dir).'/locks');
        $held = $lock->acquire($run->id);
        $this->store()->save($run->rolledBack(time(), 'undone'));
        $this->announcer()->announceEnded();
        $this->assertHeard([]);

        $lock->release($held);
        $this->announcer()->announceEnded();
        $this->assertHeard([RunRolledBack::class]);
    }

    /** The request that stopped or undid it was killed before it did: the run went on. */
    public function test_a_run_that_carries_on_was_neither_stopped_nor_undone(): void
    {
        $run = $this->running();
        $actors = new RunActors($this->store()->dir().'/'.$run->id);
        $actors->record(RunActors::STARTED, 1);
        $actors->record(RunActors::STOPPED, 2);
        $actors->record(RunActors::UNDONE, 2);
        (new StepRunner(EnglishTranslator::make(), $this->store(), $this->createStub(Steps::class), fn (): int => time()))->step($run->id);

        $this->assertFalse($actors->has(RunActors::STOPPED));
        $this->assertFalse($actors->has(RunActors::UNDONE));
        $this->assertSame(1, $actors->userId(RunActors::STARTED));
    }

    /**
     * An empty list would have Composer update everything, and a name reaches its command line.
     *
     * @param list<string> $packages
     */
    #[TestWith([[]])]
    #[TestWith([['acme/one', '--with-all-dependencies']])]
    #[TestWith([["acme/one\n"]])]
    public function test_it_only_starts_with_package_names(array $packages): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->starter()->start($packages);
    }

    /** What an ordinary request does, in a process of its own: it is the end of it that announces. */
    public function test_a_request_announces_the_end_it_booted_with_when_it_is_over(): void
    {
        $this->store()->save($this->running()->finished(time(), 'done'));
        $request = fn (string $boots): string => (string) shell_exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, __DIR__.'/../fixtures/announce-after-response.php', $this->dir, $boots])));

        $this->assertSame('', $request('fails'));
        $this->assertSame("response\nRunFinished\n", $request('boots'));
        $this->assertSame("response\n", $request('boots'));
    }

    /** Its files are back, its database is not yet: see PendingUndo. */
    public function test_an_undo_is_announced_once_its_database_changes_are_reversed(): void
    {
        $run = $this->running();
        $pending = $this->store()->dir().'/'.$run->id.'/migrations.pending';
        touch($pending);
        $this->store()->save($run->rolledBack(time(), 'undone'));
        $this->announcer()->announceEnded();
        $this->assertHeard([]);

        unlink($pending);
        $this->announcer()->announceEnded();
        $this->assertHeard([RunRolledBack::class]);
    }

    /** The command line is not kept out while packages are half moved, and listeners are code from them. */
    public function test_nothing_is_announced_by_a_start_refused_over_an_unfinished_swap(): void
    {
        $this->store()->save($this->running()->finished(time(), 'done'));
        mkdir($this->dir.'/vendor');
        touch(Swapping::path($this->dir.'/vendor'));

        try {
            $this->starter()->start(['acme/one']);
            $this->fail('It started over an unfinished swap.');
        } catch (RefusedException) {
        }

        $this->assertHeard([]);
        $this->assertNotNull(RunStore::ended($this->store()->dir()));
    }

    /** A slow listener would otherwise have every other start and undo refused as "in progress". */
    public function test_listeners_do_not_hold_the_start_lock(): void
    {
        $free = [];
        $listener = function () use (&$free): void {
            $lock = new StartLock(StorageDir::of($this->dir).'/locks');
            $free[] = $lock->acquire();
            $lock->release();
        };
        $this->events->listen(RunFinished::class, $listener);
        $this->events->listen(RunStarted::class, $listener);

        $this->store()->save($this->running()->finished(time() - 5, 'done'));
        $run = $this->starter()->start(['acme/two']);
        $this->store()->save($run->finished(time(), 'done'));
        $this->starter()->exclusively(fn (): null => null);

        $this->assertSame([true, true, true], $free);
    }

    /** It was read as failed, and undone before the retry got the lock. */
    public function test_a_run_undone_meanwhile_is_not_retried(): void
    {
        $failed = $this->running()->enteredPhase('finalise', time())->failed('no', 'finalise → assets', time(), 'failed');
        $this->store()->save($failed->rolledBack(time(), 'undone'));

        $this->assertNull($this->starter()->retryFinishing($failed, 'again'));
        $this->assertSame(Run::ROLLBACK, $this->store()->load($failed->id)?->state);
    }

    /** Stop is a button: whichever process honours it, nobody typed it. */
    public function test_a_stop_is_never_from_the_command_line(): void
    {
        Stopping::stop(EnglishTranslator::make(), $this->store(), $this->running(), 'admin', $this->dir, 1);

        $this->assertFalse((new RunActors($this->store()->dir().'/'.$this->store()->latest()->id))->fromConsole(RunActors::STOPPED));
    }

    public function test_a_stop_is_told_apart_from_a_failure(): void
    {
        $run = $this->running();
        Stopping::stop(EnglishTranslator::make(), $this->store(), $run, 'admin', $this->dir);
        $this->announcer()->announceEnded();

        $this->assertHeard([RunStopped::class]);
    }

    public function test_an_undo_is_told_apart_from_a_run_that_put_itself_back(): void
    {
        $run = $this->running();
        $this->store()->save($run->revertedAfter('the site stopped answering', 'finalise → health', ['put back'], time()));
        $this->announcer()->announceEnded();

        $undone = $this->running();
        (new RunActors($this->store()->dir().'/'.$undone->id))->record(RunActors::UNDONE, null);
        $this->store()->save($undone->rolledBack(time(), 'undone'));
        $this->announcer()->announceEnded();

        $this->assertHeard([RunRolledBack::class, RunRolledBack::class]);
        $this->assertSame([true, false], array_map(fn (RunEvent $event): bool => $event instanceof RunRolledBack && $event->automatic, $this->heard));
    }

    /** Where there is no Flarum to dispatch anything, only files: see Unfinished. */
    public function test_a_run_put_back_before_flarum_boots_is_announced_by_a_request_that_does(): void
    {
        $run = $this->running();
        SwapRecord::for(EnglishTranslator::make(), $this->dir, $this->dir.'/vendor', $run->id)->putBack('it was cut off', []);
        $this->announcer()->announceEnded();

        $this->assertHeard([RunRolledBack::class]);
    }

    public function test_a_listener_that_throws_is_logged_and_does_not_stop_the_run(): void
    {
        $this->events->listen(RunStarted::class, fn (): never => throw new \RuntimeException('no webhook today'));
        $run = $this->starter()->start(['acme/one']);

        $this->assertSame($run->id, $this->store()->latest()?->id);
        $this->assertStringContainsString('no webhook today', implode("\n", $this->logged));
    }

    /** @param list<class-string> $events */
    private function assertHeard(array $events): void
    {
        $this->assertSame($events, array_map(fn (RunEvent $event): string => $event::class, $this->heard));
    }

    private function running(): Run
    {
        $run = Run::start('r'.bin2hex(random_bytes(4)), time());
        mkdir($this->store()->dir().'/'.$run->id, 0775, true);
        $this->store()->save($run);

        return $run;
    }

    private function store(): RunStore
    {
        return new RunStore(EnglishTranslator::make(), StorageDir::of($this->dir).'/runs');
    }

    private function announcer(): RunAnnouncer
    {
        return new RunAnnouncer($this->store(), $this->events, new class($this->logged) extends AbstractLogger {
            /** @param list<string> $lines */
            public function __construct(private array &$lines)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        });
    }

    private function starter(): RunStarter
    {
        $runner = new StepRunner(EnglishTranslator::make(), $this->store(), $this->createStub(Steps::class), fn (): int => time());
        $paths = new Paths(['base' => $this->dir, 'public' => $this->dir, 'storage' => $this->dir, 'vendor' => $this->dir.'/vendor']);

        return new RunStarter(EnglishTranslator::make(), $this->store(), $runner, $paths, $this->announcer(), new HostChecks(EnglishTranslator::make(), new Container(), []));
    }
}
