<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Host\HostChecks;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Work\PendingUndo;
use Flarum\ExtensionManager\Work\SavedManifests;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Foundation\Paths;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\User;
use InvalidArgumentException;

/**
 * The one way a run starts, from the admin page and from the command line. What
 * drives it from there is up to whoever asked for it: see Drivers and StepRunner.
 */
class RunStarter
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected RunStore $runs,
        protected StepRunner $runner,
        protected Paths $paths,
        protected RunAnnouncer $announcer,
        protected HostChecks $checks,
    ) {
    }

    /** Composer's own pattern: a name is the one thing somebody types that reaches its command line. */
    public static function isPackageName(string $name): bool
    {
        return preg_match('#^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$#D', $name) === 1;
    }

    /**
     * @param list<string> $packages
     * @param string $mode 'install', 'update' or 'remove'
     * @param array<string,string> $repin package => the version its requirement is raised to
     * @throws RefusedException saying what is in the way
     */
    public function start(array $packages, string $mode = 'update', array $repin = [], ?User $actor = null): Run
    {
        // Without a name, Composer would update everything.
        if ($packages === [] || array_filter($packages, self::isPackageName(...)) !== $packages) {
            throw new InvalidArgumentException('A run needs the names of its packages, as vendor/name.');
        }

        $this->refuseIfAHostCheckDoes();

        $run = $this->locked(function () use ($packages, $mode, $repin, $actor): Run {
            $this->refuseUnlessClear();

            return $this->create($packages, $mode, $repin, $actor);
        });

        $this->announcer->announceEnded();
        $this->announcer->started($run, $actor);

        return $run;
    }

    /**
     * Puts back what a run that was cut off left in composer.json and
     * composer.lock, for a caller that reads them to decide what to start.
     * start() does the same, but by then that has been decided.
     *
     * @throws RefusedException for whatever start() would refuse
     */
    public function settle(): void
    {
        $this->refuseIfAHostCheckDoes();
        $this->locked($this->refuseUnlessClear(...));
    }

    protected function refuseIfAHostCheckDoes(): void
    {
        if (($refusal = $this->checks->refusal()) !== null) {
            throw new RefusedException($refusal, 'host_check_refused');
        }
    }

    /**
     * Runs a run that failed while Finishing up again, from that phase's first step:
     * each of them can be repeated.
     *
     * @return Run|null null when it is no longer the latest run, or no longer failed there
     * @throws RefusedException
     */
    public function retryFinishing(Run $run, string $note): ?Run
    {
        return $this->exclusively(function () use ($run, $note): ?Run {
            $run = $this->runs->latest()?->id === $run->id ? $this->runs->load($run->id) : null;

            if ($run === null || $run->state !== Run::FAILED || $run->phase !== 'finalise') {
                return null;
            }

            $run = $run->finalising(time(), $note);
            $this->runs->save($run);

            return $run;
        });
    }

    /**
     * For what makes a run that ended end again: an undo, a retry. How it ended is
     * announced first, while its record still says so.
     *
     * @template T
     * @param \Closure():T $work
     * @return T
     * @throws RefusedException when a start, an undo or a retry is under way, or the lock cannot be made
     */
    public function exclusively(\Closure $work): mixed
    {
        // Nothing keeps the command line out while packages are half moved, and listeners come from them.
        if (! Swapping::present($this->paths->vendor)) {
            $this->announcer->announceEnded();
        }

        return $this->locked($work);
    }

    /**
     * Under the installation-wide start lock: see StartLock. No listener runs in
     * here, or a slow one would have everything else refused meanwhile.
     *
     * @template T
     * @param \Closure():T $work
     * @return T
     * @throws RefusedException
     */
    protected function locked(\Closure $work): mixed
    {
        $lock = new StartLock(StorageDir::of($this->paths->storage).'/locks');

        try {
            $free = $lock->acquire();
        } catch (StartLockUnwritable $e) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.start.lock_unwritable', ['path' => $e->path]), 'start_lock_unwritable', 500);
        }

        if (! $free) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.start.in_progress'), 'run_in_progress', 409);
        }

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    protected function refuseUnlessClear(): void
    {
        $latest = $this->runs->latest();

        // An undo that was cut off may still have the database to take back, which only the latest run is asked for.
        if (($unfinished = PendingUndo::refusal($this->translator, $latest, $this->paths)) !== null) {
            throw new RefusedException($unfinished, 'undo_unfinished', 409);
        }

        // Settling that undo can have changed its record.
        $latest = $this->runs->latest();

        if ($latest !== null && ! $latest->isFinished()) {
            // With its age, so the admin can tell a working update from a dead one: abandoning it is their call.
            $age = time() - $latest->movedAt;

            throw new RefusedException($age > 120
                ? $this->translator->trans('flarum-extension-manager.api.start.in_progress_stale', ['minutes' => round($age / 60)])
                : $this->translator->trans('flarum-extension-manager.api.start.in_progress'), 'run_in_progress', 409);
        }

        // A swap still being finished or put back: a new run would take its marker over.
        if (Swapping::present($this->paths->vendor)) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.start.swap_unfinished'), 'run_in_progress', 409);
        }

        /*
         * A run that failed before its new lock was meant to stay, and could not
         * put the old one back itself (a worker killed mid-item, a request the
         * host cut off). Without this the new run saves the already-new lock as
         * its starting point, plans nothing and reports the site up to date while
         * vendor/ still has the old code.
         */
        if ($latest !== null) {
            SavedManifests::afterFailedRun($latest, $this->workDir($latest->id)->root(), $this->paths->base);
        }
    }

    /**
     * @param list<string> $packages
     * @param array<string,string> $repin
     */
    protected function create(array $packages, string $mode, array $repin, ?User $actor): Run
    {
        $id = 'r'.date('Ymd-His').'-'.bin2hex(random_bytes(3));

        $work = $this->workDir($id)->create();
        $work->remember($packages, $mode, $repin);
        (new RunActors($work->root()))->record(RunActors::STARTED, $actor?->id);

        return $this->runner->begin($id);
    }

    protected function workDir(string $id): WorkDir
    {
        return new WorkDir($this->translator, $this->paths->storage, $id);
    }
}
