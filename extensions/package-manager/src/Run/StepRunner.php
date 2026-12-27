<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Composer\Downloader\TransportException;
use Error;
use Flarum\Locale\TranslatorInterface;
use GuzzleHttp\Exception\GuzzleException;
use PDOException;
use Throwable;

/**
 * Advances a run by exactly one unit of work.
 *
 * This is the answer to the constraint that actually matters. Memory was
 * never the thing stopping updates on shared hosting — `max_execution_time` was,
 * and every other limit that punishes one long operation. So nothing here loops:
 * a call does one item and returns. Progress becomes a function of how many
 * times something calls step(), and it stops mattering whether that something is
 * the admin screen polling, a cron tick, or a queue worker.
 *
 * A host with a thirty second ceiling can therefore complete an update that
 * takes ten minutes, which no amount of optimisation would have achieved.
 *
 * Two rules it never breaks:
 *
 *   - **It always says what it did.** Calling step() on a finished run returns
 *     that run unchanged rather than doing nothing quietly. Silence is what makes
 *     a stuck update indistinguishable from a working one.
 *   - **It never skips work because something looks busy.** A stale run is
 *     reported to the caller with its age; it is not a reason to refuse. That
 *     refusal, done silently, would let one dead task block every later update
 *     forever.
 */
class StepRunner
{
    /**
     * True when the last call to step() did nothing because another driver was
     * already working on the run. Not an error — the caller should report it and
     * carry on polling.
     */
    protected bool $busy = false;

    /**
     * True when the last call to step() left the run on the same item on
     * purpose — the work is done but its effect is not live yet. The caller
     * should keep polling, and should not treat the pause as progress.
     */
    protected bool $waiting = false;

    /**
     * True when the wait can only be ended by a web request — see
     * NeedsWebRequest. A queue worker or terminal should stop asking.
     */
    protected bool $needsWeb = false;

    /**
     * A factory is preferred over a fixed Steps, so the run id is an argument
     * rather than something the container decided once and remembered. Inside a
     * queue worker — a long-lived process — a remembered one carries the
     * previous run's staging directory and journal into the next run. A bare
     * Steps is still accepted, because tests supply deterministic work with no
     * run of its own.
     *
     * @param callable():int $clock
     */
    public function __construct(
        protected TranslatorInterface $translator,
        protected RunStore $store,
        protected Steps|StepsFactory $steps,
        protected $clock,
        protected ?string $lockDir = null,
    ) {
    }

    protected function stepsFor(string $runId): Steps
    {
        return $this->steps instanceof StepsFactory
            ? $this->steps->for($runId)
            : $this->steps;
    }

    public function wasBusy(): bool
    {
        return $this->busy;
    }

    public function wasWaiting(): bool
    {
        return $this->waiting;
    }

    public function needsWebRequest(): bool
    {
        return $this->needsWeb;
    }

    public function begin(string $id): Run
    {
        $run = Run::start($id, $this->now(), $this->translator->trans('flarum-extension-manager.api.run.starting'));
        $this->store->save($run);

        return $run;
    }

    /**
     * One unit of work. Safe to call as often as you like, from anywhere.
     */
    public function step(string $id): Run
    {
        $this->busy = false;
        $this->waiting = false;
        $this->needsWeb = false;

        $run = $this->store->load($id);

        if ($run === null) {
            throw new \RuntimeException("No run called $id");
        }

        if ($run->isFinished()) {
            return $run;
        }

        /*
         * One driver at a time.
         *
         * The whole point of the design is that anything can turn the handle —
         * the admin page polling, a cron tick, a queue worker — and on a forum
         * that has a queue, two of them WILL run at once. Without this, both
         * read the same index, both do the same item, and a package gets applied
         * twice.
         *
         * Non-blocking on purpose. A second driver arriving mid-step should say
         * "someone else has it" and let the caller poll again, not queue up
         * behind a lock and pile requests on a host that is already busy.
         */
        $lock = $this->acquire($id);

        if ($lock === null) {
            $this->busy = true;

            return $run;
        }

        try {
            return $this->work($run);
        } finally {
            $this->lock()->release($lock);
        }
    }

    /**
     * Run some work under the run's lock, or refuse while a step holds it: what
     * Stop uses so it never lands in the middle of a step.
     */
    public function whileHolding(string $id, string $busy, \Closure $work): mixed
    {
        $lock = $this->acquire($id);

        if ($lock === null) {
            throw new \Flarum\ExtensionManager\Exception\RefusedException($busy, 'run_in_progress', 409);
        }

        try {
            return $work();
        } finally {
            $this->lock()->release($lock);
        }
    }

    /** @return resource|null */
    protected function acquire(string $id)
    {
        return $this->lock()->acquire($id);
    }

    protected function lock(): RunLock
    {
        return new RunLock($this->translator, $this->lockDir);
    }

    /**
     * The queue gave up on the job driving this run. That fails the run only
     * when nothing else has it in hand: not while another driver holds its lock
     * (the queue hands a job out again while its first worker is still on a long
     * step), nor once its files have moved. A swap cut off is settled by the
     * next web request, and after it only repeatable steps are left, which the
     * admin page or the next visit carries on.
     */
    public function workerStopped(string $id, Throwable $e): void
    {
        $lock = $this->acquire($id);

        if ($lock === null && ! RunLock::heldHere($id)) {
            return;
        }

        try {
            $run = $this->store->load($id);

            if ($run === null || $run->isFinished() || $this->store->filesMoved($id)) {
                return;
            }

            $error = $this->translator->trans('flarum-extension-manager.api.run.worker_stopped', ['error' => $e->getMessage()]);
            $step = $this->translator->trans('flarum-extension-manager.api.run.queue_worker');
            $this->store->save($run->failed($error, $step, $this->now(), $this->failedNote($step, $error)));
        } finally {
            if ($lock !== null) {
                $this->lock()->release($lock);
            }
        }
    }

    protected function work(Run $run): Run
    {
        $id = $run->id;

        /*
         * Re-read inside the lock. Between loading it above and taking the lock,
         * another driver may have finished a step — carrying on from the stale
         * copy would repeat that item.
         */
        $run = $this->store->load($id) ?? $run;

        if ($run->isFinished()) {
            return $run;
        }

        /*
         * Stop pressed while a step held the lock: honoured here, between items.
         * Past the phases a stop can end, no new Stop is accepted; one accepted
         * just before is still honoured on the apply phase's first step, which
         * plans the swap and moves nothing.
         */
        $stop = Stopping::allowed($run) ? Stopping::pending($this->store->dir(), $id) : Stopping::close($this->store->dir(), $id);

        if ($stop !== null && (Stopping::allowed($run) || ($run->phase === 'apply' && $run->total() === 0))) {
            return Stopping::stop($this->translator, $this->store, $run, $stop['name'], $stop['base'], $stop['actor']);
        }

        // It goes on: whoever stopped or undid it was cut off before they did.
        (new RunActors($this->store->dir().'/'.$id))->forget(RunActors::STOPPED, RunActors::UNDONE);

        $phase = $run->phase;
        $item = null;
        $steps = $this->stepsFor($id);

        try {
            /*
             * Deciding what a phase consists of is itself a unit of work — on a
             * constrained host, planning IS the expensive step, so it must be
             * allowed a whole request of its own rather than being squeezed in
             * before the first item.
             */
            if ($run->total() === 0 && $run->index === 0) {
                $items = $steps->itemsFor($phase, $run);

                if ($items === []) {
                    return $this->leavePhase($run);
                }

                $run = $run->withItems($items, $this->now());
                $this->store->save($run);

                return $run;
            }

            $item = $run->current();

            if ($item === null) {
                return $this->leavePhase($run);
            }

            try {
                $note = $steps->doItem($phase, $item, $run);
            } catch (Reverted $reverted) {
                /*
                 * The step has already put the tree back; all that is left is
                 * to record it as such. Deliberately NOT the ordinary failure
                 * path, which would leave the screen offering a rollback of a
                 * tree that is already correct.
                 */
                $run = $run->revertedAfter(
                    $reverted->getMessage(),
                    "$phase → $item",
                    [
                        $this->failedNote("$phase → $item", $reverted->getMessage()),
                        $this->translator->trans('flarum-extension-manager.api.run.put_back', ['undone' => $this->undoneList($reverted->undone)]),
                    ],
                    $this->now(),
                    $phase,
                    $item
                );
                $this->store->save($run);

                return $run;
            } catch (NotYet $waiting) {
                /*
                 * Not done, not failed — and the index does NOT move.
                 *
                 * A step that has done everything it can but whose effect is
                 * not live yet used to have no way to say so, so it said "done"
                 * and put the caveat in the log. The run then went green while
                 * the site was still serving code that did not match its own
                 * database. Every driver calls step() again on its own, so
                 * staying on the item costs nothing.
                 */
                $this->waiting = true;
                $this->needsWeb = $waiting instanceof NeedsWebRequest;
                $run = $run->waiting($this->now(), $waiting->getMessage());
                $this->store->save($run);

                return $run;
            }

            /*
             * Saved AFTER the work, which means a process killed in between
             * repeats this item on resume. That is deliberate and it is why
             * doItem must be idempotent: repeating work is recoverable, skipping
             * it silently is not.
             */
            $run = $run->advanced($this->now(), $note);
            $this->store->save($run);

            if ($run->index >= $run->total()) {
                return $this->leavePhase($run);
            }

            return $run;
        } catch (Throwable $e) {
            $where = $item === null ? "$phase (planning)" : "$phase → $item";
            $error = $this->describe($e);
            $run = $run->failed($error, $where, $this->now(), $this->failedNote($where, $error), $phase, $item);
            $this->store->save($run);

            return $run;
        }
    }

    /** Move to the next phase, or finish if that was the last one. */
    protected function leavePhase(Run $run): Run
    {
        // A Stop accepted during this phase's last item is honoured before the
        // next phase can begin (after fetch, that is the swap).
        if (Stopping::allowed($run) && ($stop = Stopping::pending($this->store->dir(), $run->id)) !== null) {
            return Stopping::stop($this->translator, $this->store, $run, $stop['name'], $stop['base'], $stop['actor']);
        }

        $order = Run::PHASES;
        $at = array_search($run->phase, $order, true);
        $next = $at === false ? null : ($order[$at + 1] ?? null);

        $run = $next === null
            ? $run->finished($this->now(), $this->translator->trans('flarum-extension-manager.api.run.finished'))
            : $run->enteredPhase($next, $this->now(), $this->translator->trans('flarum-extension-manager.api.run.finished_phase', ['phase' => $run->phase]));

        $this->store->save($run);

        return $run;
    }

    /**
     * What a failed step tells the admin.
     *
     * The extension's own failures already carry a translated sentence. A
     * database, network or PHP error from underneath it, which may come from
     * Flarum, Composer or another extension, is put into one that says what
     * kind of thing went wrong, with the original message kept as the detail
     * an admin or a support thread needs.
     */
    public function describe(Throwable $e): string
    {
        $key = match (true) {
            // Laravel's QueryException is one of these.
            $e instanceof PDOException => 'failed_database',
            $e instanceof GuzzleException, $e instanceof TransportException => 'failed_network',
            $e instanceof Error => 'failed_internal',
            default => null,
        };

        return $key === null
            ? $e->getMessage()
            : $this->translator->trans('flarum-extension-manager.api.run.'.$key, ['error' => $e->getMessage()]);
    }

    /** The log line for a failed step. */
    public function failedNote(string $step, string $error): string
    {
        return $this->translator->trans('flarum-extension-manager.api.run.failed_during', ['step' => $step, 'error' => $error]);
    }

    /** @param list<string> $undone */
    public function undoneList(array $undone): string
    {
        return implode(', ', $undone) ?: $this->translator->trans('flarum-extension-manager.api.run.nothing_to_undo');
    }

    protected function now(): int
    {
        return ($this->clock)();
    }
}
