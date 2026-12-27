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
use Flarum\ExtensionManager\Run\RunActors;
use Flarum\ExtensionManager\Run\RunLock;
use Flarum\ExtensionManager\Run\RunStarter;
use Flarum\ExtensionManager\Run\RunStore;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Foundation\Paths;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\User;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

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
        protected RunStarter $starter,
    ) {
    }

    protected function composer(): ComposerRunner
    {
        return ComposerRunner::forSite($this->translator, $this->paths->base, $this->paths->storage);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();

        // No update may start from files this is about to move.
        return $this->starter->exclusively(fn (): ResponseInterface => $this->undo(Arr::get((array) $request->getParsedBody(), 'run'), $actor));
    }

    /** @param mixed $confirmed the run the admin confirmed undoing, when the page named one */
    protected function undo(mixed $confirmed, User $actor): ResponseInterface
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

        // Refused for the reasons RunStore::undoable() gives: here, which one.
        if (in_array($run->state, [Run::DONE, Run::FAILED], true) && ! $this->runs->undoable($run)) {
            $work = (new WorkDir($this->translator, $this->paths->storage, $run->id))->root();

            if (is_file($work.'/'.SwapFinisher::ABANDONED)) {
                throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.repaired_by_hand'), 'repaired_by_hand');
            }

            if (! is_file($work.'/composer.lock.before') && ! is_file($work.'/journal.jsonl')) {
                throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.nothing_changed'), 'nothing_to_roll_back');
            }

            if (RunStore::putBackWhenStopped($work)) {
                throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.put_back_when_stopped'), 'nothing_to_roll_back');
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
         * A run killed before it could put them back, or whose restore could not
         * write them, leaves the manifests describing a site that does not
         * exist, and the version of this that refused on an empty journal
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
        $finisher = SwapFinisher::for(
            $this->translator,
            $this->paths->base,
            $this->paths->vendor,
            $this->paths->storage,
            $run->id,
            $composer,
            fn (): array => (new Opcache($this->translator))->clear()
        );
        $restore = new Restore(
            $this->translator,
            $this->paths->vendor,
            $workDir->root(),
            $journal,
            $finisher,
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
            $actors = new RunActors($workDir->root());
            $actors->record(RunActors::UNDONE, $actor->id);

            try {
                ['undone' => $undone, 'note' => $note] = $restore->run();
            } catch (Throwable $e) {
                // Refused. Once it is going back, a later request finishes this admin's undo.
                if (! $finisher->goingBack()) {
                    $actors->forget(RunActors::UNDONE);
                }

                throw $e;
            }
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
