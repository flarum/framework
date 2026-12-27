<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Api\Controller;

use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Apply\Refresh;
use Flarum\ExtensionManager\Apply\Restore;
use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Host\Opcache;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunLock;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Run\StartLock;
use Flarum\ExtensionManager\Run\StartLockUnwritable;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Put everything back the way it was.
 *
 * Works on a finished run AND on one that died halfway. That is the whole
 * claim: the journal records what was about to happen before it happened, so an
 * interrupted update is as recoverable as a completed one. What it refuses, it
 * refuses before anything has changed.
 */
class RollbackController implements RequestHandlerInterface
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected RunStore $runs,
        protected Paths $paths,
    ) {
    }

    protected function composer(): ComposerRunner
    {
        return ComposerRunner::forSite($this->translator, $this->paths->base, $this->paths->storage);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        // No update may start from files this is about to move.
        $start = new StartLock(StorageDir::of($this->paths->storage).'/locks');

        try {
            $free = $start->acquire();
        } catch (StartLockUnwritable $e) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.start.lock_unwritable', ['path' => $e->path]), 'start_lock_unwritable', 500);
        }

        if (! $free) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.start.in_progress'), 'run_in_progress', 409);
        }

        try {
            return $this->undo(Arr::get((array) $request->getParsedBody(), 'run'));
        } finally {
            $start->release();
        }
    }

    /** @param mixed $confirmed the run the admin confirmed undoing, when the page named one */
    protected function undo(mixed $confirmed): ResponseInterface
    {
        $run = $this->runs->latest();

        if ($run === null) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.nothing'), 'nothing_to_roll_back', 404);
        }

        // Started while the confirmation was open: it said nothing about this one.
        if ($confirmed !== null && $confirmed !== $run->id) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.newer_run'), 'newer_run', 409);
        }

        if ($run->state === Run::ROLLBACK) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.already'), 'nothing_to_roll_back', 409);
        }

        // Never across a core version change: see RunStore::undoable().
        if (in_array($run->state, [Run::DONE, Run::FAILED], true) && ! $this->runs->undoable($run)) {
            $work = (new WorkDir($this->translator, $this->paths->storage, $run->id))->root();

            if (is_file($work.'/'.SwapFinisher::ABANDONED)) {
                throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.repaired_by_hand'), 'repaired_by_hand');
            }

            if (! is_file($work.'/composer.lock.before') && ! is_file($work.'/journal.jsonl')) {
                throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.nothing_changed'), 'nothing_to_roll_back');
            }

            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.core_changed'), 'core_changed');
        }

        $workDir = new WorkDir($this->translator, $this->paths->storage, $run->id);
        $journal = new Journal($this->translator, $workDir->journalPath());

        /*
         * An empty journal does NOT mean nothing changed.
         *
         * The plan phase runs Composer with --no-install, and Composer rewrites
         * composer.json and composer.lock the moment it succeeds — before a
         * single file has been moved, so before the journal has anything in it.
         * A run that then fails leaves the manifests describing a site that does
         * not exist, and the version of this that refused on an empty journal
         * said "that update never got as far as changing anything", which was
         * simply false. Found by a `composer remove` that updated both files and
         * then exited non-zero.
         *
         * So the question is not "is there a journal" but "is there anything
         * saved to put back".
         */
        $savedLock = $workDir->root().'/composer.lock.before';

        if (! $journal->exists() && ! is_file($savedLock)) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.nothing_changed'), 'nothing_to_roll_back');
        }

        /*
         * The same Restore the run uses when it undoes itself. Two copies of
         * "put it back" — one for the button, one for the automatic path — is
         * exactly the pair that drifts, and the half that drifts is Composer's
         * record, which fails silently and months later.
         */
        $composer = $this->composer();
        $restore = new Restore(
            $this->translator,
            $this->paths->vendor,
            $workDir->root(),
            $journal,
            SwapFinisher::for(
                $this->translator,
                $this->paths->base,
                $this->paths->vendor,
                $this->paths->storage,
                $run->id,
                $composer,
                fn (): array => (new Opcache($this->translator))->clear()
            ),
            new Refresh($this->translator, $this->paths->base, $this->paths->storage, $composer)
        );

        /*
         * The run's own lock, the one the step driver holds while it works. The
         * page calls a run stale after two minutes, but a step can take ten, so
         * without it an admin could roll back while a queue worker was still
         * applying the same run (and a double click gave two restores at once).
         * The worker would then save "running" over "rolled back" and carry on.
         * Under the lock that cannot happen: the step driver re-reads the run
         * once it holds the lock and stops at one that is rolled back.
         */
        $lock = new RunLock($this->translator, StorageDir::of($this->paths->storage).'/locks');
        $held = $lock->acquire($run->id);

        if ($held === null) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.busy'), 'run_busy', 409);
        }

        try {
            if (($this->runs->load($run->id)->state ?? Run::ROLLBACK) === Run::ROLLBACK) {
                throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.already'), 'nothing_to_roll_back', 409);
            }

            // A refusal (a database change that cannot be reversed) changes nothing
            // and reaches the admin as a RefusedException. The put-back records the run.
            ['undone' => $undone, 'note' => $note] = $restore->run();
        } finally {
            $lock->release($held);
        }

        return new JsonResponse([
            'undone' => $undone,
            'run' => $this->runs->present($this->runs->latest()),
            'next' => $note,
        ]);
    }
}
