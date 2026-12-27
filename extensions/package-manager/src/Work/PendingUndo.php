<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\Database\Migrator;
use Flarum\Extension\ExtensionManager;
use Flarum\ExtensionManager\Apply\Journal;
use Flarum\ExtensionManager\Apply\Refresh;
use Flarum\ExtensionManager\Apply\Rollback;
use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Run\Run;
use Flarum\ExtensionManager\Run\RunLock;
use Flarum\ExtensionManager\Run\SwapRecord;
use Flarum\Foundation\Paths;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * The second half of an undo: reversing the database, in a request booted
 * from the restored code. See MigrationLedger for why it cannot happen in the
 * undo request itself. Called for the latest run by the Extension Manager page's
 * state request (StateController) and the dashboard's (UpdatesController), so it
 * finishes the next time either is open, even if the page was closed meanwhile.
 */
class PendingUndo
{
    /**
     * For a new run: finish() leaves an undo that another request is finishing alone,
     * and only the latest run's is ever looked at again.
     *
     * @return string|null why a new run must wait
     */
    public static function refusal(TranslatorInterface $translator, ?Run $run, Paths $paths): ?string
    {
        if (($error = self::finish($translator, $run, $paths)) !== null || $run === null) {
            return $error;
        }

        return (new MigrationLedger($translator, (new WorkDir($translator, $paths->storage, $run->id))->root()))->pending()
            ? $translator->trans('flarum-extension-manager.api.start.undo_unfinished')
            : null;
    }

    /** @return string|null why it could not finish, or null when there was nothing to do or it is done */
    public static function finish(TranslatorInterface $translator, ?Run $run, Paths $paths): ?string
    {
        if ($run === null) {
            return null;
        }

        $work = (new WorkDir($translator, $paths->storage, $run->id))->root();
        $ledger = new MigrationLedger($translator, $work);

        // The flags count as well as the record, which could not be saved then.
        $putBack = is_file($work.'/'.SwapFinisher::PUT_BACK);

        if ($run->state === Run::FAILED && SwapFinisher::newFilesStand($work)) {
            SwapRecord::for($translator, $paths->storage, $paths->vendor, $run->id)->finished();

            return null;
        }

        if ($run->state === Run::ROLLBACK ? ! $ledger->pending() && ! Refresh::isDue($work) : ! $putBack) {
            return null;
        }

        /*
         * Reached from the page's polling, so two tabs (or the dashboard
         * beside the page) can arrive together. Under the run's lock only one
         * reverses anything; the other finds it busy and the next poll sees the
         * work done.
         */
        $lock = new RunLock($translator, StorageDir::of($paths->storage).'/locks');

        try {
            $held = $lock->acquire($run->id);

            if ($held === null) {
                return null;
            }

            try {
                if ($putBack) {
                    SwapRecord::for($translator, $paths->storage, $paths->vendor, $run->id)->putBack(null, (new Rollback($translator, $paths->vendor, '', new Journal($translator, $work.'/journal.jsonl')))->describe());
                }

                $ledger->finish(
                    resolve(ConnectionInterface::class),
                    resolve(Migrator::class),
                    resolve(ExtensionManager::class),
                    $paths->vendor
                );

                // An undo that was cut off and carried on before Flarum booted.
                if (Refresh::isDue($work)) {
                    $done = [];

                    return (new Refresh($translator, $paths->base, $paths->storage, ComposerRunner::forSite($translator, $paths->base, $paths->storage)))->run($work, $done);
                }
            } finally {
                $lock->release($held);
            }

            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }
}
