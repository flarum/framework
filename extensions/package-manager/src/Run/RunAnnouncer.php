<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Flarum\ExtensionManager\Event\RunEvent;
use Flarum\ExtensionManager\Event\RunFailed;
use Flarum\ExtensionManager\Event\RunFinished;
use Flarum\ExtensionManager\Event\RunRolledBack;
use Flarum\ExtensionManager\Event\RunStarted;
use Flarum\ExtensionManager\Event\RunStopped;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Dispatches the events of a run, each at most once.
 *
 * How a run ended is announced by a process that started after it did: the one
 * that ended it can hold half of the old code and half of the new, or have no
 * Flarum at all (see Unfinished), and listeners would be loaded into that.
 *
 * A listener that throws is logged: the run is what it is, and whoever is served
 * by this process has nothing to do with it.
 */
class RunAnnouncer
{
    public function __construct(
        protected RunStore $runs,
        protected Dispatcher $events,
        protected LoggerInterface $log,
    ) {
    }

    public function started(Run $run, ?User $actor): void
    {
        $this->guarded($run->id, fn (): RunEvent => new RunStarted(...$this->describe($run, RunActors::STARTED, $actor)));
    }

    /**
     * The run that ended since the last call, if one did. Not for a process that has moved files.
     *
     * @param string|null $mark see RunStore::takeEnded()
     */
    public function announceEnded(?string $mark = null): void
    {
        $run = $this->runs->takeEnded($mark);

        if ($run !== null) {
            $this->guarded($run->id, fn (): RunEvent => $this->ended($run));
        }
    }

    protected function ended(Run $run): RunEvent
    {
        $actors = $this->actors($run);

        if ($run->state === Run::ROLLBACK) {
            $byHand = $actors->has(RunActors::UNDONE);

            return new RunRolledBack(...$this->describe($run, $byHand ? RunActors::UNDONE : RunActors::STARTED), automatic: ! $byHand);
        }

        if ($run->state === Run::DONE) {
            return new RunFinished(...$this->describe($run, RunActors::STARTED));
        }

        return $actors->has(RunActors::STOPPED)
            ? new RunStopped(...$this->describe($run, RunActors::STOPPED))
            : new RunFailed(...$this->describe($run, RunActors::STARTED));
    }

    /** @return array{Run, string, list<string>, list<Change>, User|null, bool} the arguments every RunEvent takes, in order */
    protected function describe(Run $run, string $act, ?User $actor = null): array
    {
        $actors = $this->actors($run);
        $id = $actors->userId($act);

        $asked = $this->runs->asked($run->id);

        return [
            $run,
            $asked['mode'],
            $asked['packages'],
            $this->runs->changes($run->id),
            $actor ?? ($id === null ? null : User::query()->find($id)),
            $actors->fromConsole($act),
        ];
    }

    protected function actors(Run $run): RunActors
    {
        return new RunActors($this->runs->dir().'/'.$run->id);
    }

    /** @param \Closure():RunEvent $event */
    protected function guarded(string $id, \Closure $event): void
    {
        try {
            $this->events->dispatch($event());
        } catch (Throwable $e) {
            $this->log->error('[extension-manager] a listener failed on what happened to run '.$id.': '.$e->getMessage(), ['exception' => $e]);
        }
    }
}
