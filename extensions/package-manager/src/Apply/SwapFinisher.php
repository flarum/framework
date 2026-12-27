<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Apply;

use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Run\Reverted;
use Flarum\ExtensionManager\Run\SwapRecord;
use Flarum\ExtensionManager\Run\Unfinished;
use Flarum\ExtensionManager\Work\AutoloadFiles;
use Flarum\ExtensionManager\Work\ComposerRunner;
use Flarum\ExtensionManager\Work\Registrar;
use Flarum\ExtensionManager\Work\WorkDir;
use Flarum\Locale\TranslatorInterface;
use Throwable;

/**
 * Takes a site from one set of packages to the other, and back. Everything that
 * moves packages goes through here: the swap step, a failed core update, the
 * Undo button, the automatic undo, and Run\Unfinished after any of them was killed.
 *
 * What holds at every moment, including after a SIGKILL:
 *
 *  1. While packages are moving, the marker (Swapping) is up, so no request boots
 *     them. Its direction says which way they may be carried on.
 *  2. The marker comes down only over a whole set of packages, with Composer's
 *     record and autoloader and composer.lock describing that set.
 *  3. How it ended is on disk (REGISTERED, PUT_BACK) before the marker comes
 *     down. The run's record says so too, unless it could not be saved.
 *  4. Once core's database update has started, only Restore, which reverses the
 *     database too, puts the files back.
 *
 * tests/fixtures/kill-everywhere.php kills the process around each file operation
 * and checks these.
 */
class SwapFinisher
{
    /** Written before the core bridge migrates: from then on files are never put back over the database. */
    public const BRIDGE_STARTED = 'bridge.started';

    /** Written when somebody put vendor/ right by hand: this run neither carries on nor can be undone. */
    public const ABANDONED = 'abandoned';

    /** Written once a put-back is complete, before the marker goes: nothing may finish this run forwards again. */
    public const PUT_BACK = 'put.back';

    public function __construct(
        protected TranslatorInterface $translator,
        protected Swapper $swapper,
        protected Registrar $registrar,
        protected Rollback $rollback,
        protected SwapRecord $record,
        protected string $vendorDir,
        protected string $workDir,
        protected string $storagePath,
        protected ?\Closure $dropStaleCode = null,
    ) {
    }

    /** @param \Closure():mixed $dropStaleCode */
    public static function for(
        TranslatorInterface $translator,
        string $basePath,
        string $vendorDir,
        string $storagePath,
        string $runId,
        ComposerRunner $composer,
        \Closure $dropStaleCode,
    ): self {
        $work = new WorkDir($translator, $storagePath, $runId);
        $journal = new Journal($translator, $work->journalPath());

        return new self(
            $translator,
            new Swapper($translator, new Applier($translator, $vendorDir, $work->staging(), $work->trash(), $journal), $vendorDir),
            new Registrar($translator, $basePath, $work->root(), $composer),
            new Rollback($translator, $vendorDir, $work->trash(), $journal, $basePath, $work->root()),
            SwapRecord::for($translator, $storagePath, $vendorDir, $runId),
            $vendorDir,
            $work->root(),
            $storagePath,
            $dropStaleCode,
        );
    }

    /**
     * Whether a run's new packages are in place to stay, whatever its record says:
     * registered, or past the point where core's database was touched, and not put back.
     */
    public static function newFilesStand(string $workDir): bool
    {
        return ! is_file($workDir.'/'.self::PUT_BACK)
            && (is_file($workDir.'/'.Registrar::REGISTERED) || is_file($workDir.'/'.self::BRIDGE_STARTED) || is_file($workDir.'/'.self::ABANDONED));
    }

    /** This run's marker, up now; false for another run's. */
    public function guarding(): bool
    {
        return (Swapping::read($this->vendorDir)['run'] ?? null) === basename($this->workDir);
    }

    /** Whether a put-back has started: from then on nothing carries the run forwards. */
    public function goingBack(): bool
    {
        return $this->putBackDone() || ($this->guarding() && Swapping::read($this->vendorDir)['direction'] === Swapping::BACK);
    }

    /**
     * Whether the guard went away with the swap unfinished. Nothing here does
     * that, so somebody put vendor/ right by hand (Status::PROCEDURE), and
     * swapping on would stash their new files as the old version.
     */
    public function guardRemoved(): bool
    {
        return $this->storagePath !== '' && AutoloaderCopy::taken($this->workDir) && $this->rollback->changes() !== []
            && ! $this->registrar->isRegistered() && ! $this->putBackDone() && ! Swapping::present($this->vendorDir);
    }

    public function abandon(): void
    {
        $this->mark(self::ABANDONED);
    }

    /**
     * Loads every class of this package before anything is swapped.
     * Registration, the core bridge, Restore and whatever a failure reaches all
     * run in this process afterwards, and a run that replaces this package has
     * moved its files away by then. Every class, because one missing from a
     * hand-kept list fails the update at its database step.
     */
    public static function preload(): void
    {
        $src = dirname(__DIR__);
        $prefix = 'Flarum\\ExtensionManager\\';

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $name = $prefix.str_replace('/', '\\', substr($file->getPathname(), strlen($src) + 1, -4));
                class_exists($name) || interface_exists($name) || trait_exists($name) || enum_exists($name);
            }
        }
    }

    public function bridgeStarted(): bool
    {
        return is_file($this->workDir.'/'.self::BRIDGE_STARTED);
    }

    public function putBackDone(): bool
    {
        return is_file($this->workDir.'/'.self::PUT_BACK);
    }

    /**
     * Finish; on failure put everything back, unless the core bridge has started
     * (rethrown, marker left up: the next request finishes forwards).
     *
     * @param list<Change> $plan
     * @param \Closure():string|null $bridge
     * @return array{prunedFiles:bool, bridged:?string}
     * @throws Reverted when it ended put back
     */
    public function finishOrPutBack(array $plan, ?\Closure $bridge = null): array
    {
        try {
            return $this->finish($plan, $bridge);
        } catch (Reverted $e) {
            // The bridge's Restore has been through putBack() already.
            throw $e;
        } catch (Throwable $e) {
            if ($this->bridgeStarted()) {
                throw $e;
            }

            try {
                $undone = $this->putBack($e->getMessage())['undone'];
            } catch (Throwable $second) {
                // The first one is why; the next request puts everything back.
                throw new \RuntimeException($e->getMessage().' '.$second->getMessage(), 0, $e);
            }

            throw new Reverted($e->getMessage(), $undone);
        }
    }

    /**
     * @param list<Change> $plan
     * @param \Closure():string|null $bridge brings the database up to date for a
     *        core that moved; called after the rebuild and before the forum reopens
     * @return array{prunedFiles:bool, bridged:?string}
     */
    public function finish(array $plan, ?\Closure $bridge = null): array
    {
        $registered = $this->registrar->isRegistered();
        $this->guard(Swapping::FORWARD, ! $registered);
        $result = ['prunedFiles' => false];

        // Registered means every package is in place and the entries rebuilt: swapping
        // again would only withdraw the autoload.files entries the rebuild wrote.
        if (! $registered) {
            $this->withdraw($plan);
            $this->stayOnLoadedVersions();
            $result = $this->swapper->swapAll($plan);
            $this->swapper->admit($plan, $this->registrar->inProcess());
            $this->registrar->register();
        }

        $bridged = $bridge !== null ? $bridge() : null;
        $this->record->finished();
        $this->reopen();

        return $result + ['bridged' => $bridged];
    }

    /**
     * Every package the journal says was moved, back from the trash; composer.json
     * and composer.lock back from the run's copies; the autoloader rebuilt for them.
     *
     * @param ?string $why what went wrong; null when an admin asked for it
     * @param bool $compose false when Composer keeps being killed here: the copy from before the swap is used instead
     * @param (\Closure():void)|null $database run once the forum is closed, before anything
     *        moves: the version Flarum records must go back with its files, or every page asks for an update
     * @return array{undone: list<string>, rebuildError: ?string} rebuildError when Composer
     *         could not rebuild the autoloader and the copy stands in for it
     */
    public function putBack(?string $why, bool $compose = true, ?\Closure $database = null): array
    {
        self::preload();
        $this->guard(Swapping::BACK);
        $database === null ?: $database();
        // Left by an earlier undo of this run: from here it would say this one is complete.
        @unlink($this->workDir.'/'.self::PUT_BACK);
        $this->withdraw($this->rollback->changes());
        $this->stayOnLoadedVersions();
        $undone = $this->rollback->run();
        $error = null;
        $this->swapper->admit($this->rollback->changes());

        try {
            if (! $compose && AutoloaderCopy::fromBeforeTheSwap($this->workDir)) {
                AutoloaderCopy::putBack($this->vendorDir, $this->workDir);
            } else {
                $this->registrar->rebuild();
            }
        } catch (Throwable $e) {
            if (! AutoloaderCopy::putBack($this->vendorDir, $this->workDir)) {
                throw $e;
            }

            AutoloadFiles::pruneMissing($this->vendorDir);
            $error = $e->getMessage();
        }

        $this->mark(self::PUT_BACK);
        $this->record->putBack($why, $undone);
        $this->reopen();

        return ['undone' => $undone, 'rebuildError' => $error];
    }

    /**
     * A put-back that was cut off: carried on, or only reopened when the files were all back.
     *
     * @param (\Closure():void)|null $database see putBack()
     * @return list<string> what is undone
     */
    public function resumePutBack(string $why, bool $compose = true, ?\Closure $database = null): array
    {
        if (! $this->putBackDone()) {
            return $this->putBack($why, $compose, $database)['undone'];
        }

        $undone = $this->rollback->describe();
        $this->record->putBack($why, $undone);
        $this->reopen();

        return $undone;
    }

    /**
     * Refuses a put-back that could not be completed, before it closes the forum.
     * One already under way is past refusing.
     *
     * @throws RefusedException
     */
    public function refuseUnlessPossible(): void
    {
        if (is_file($this->workDir.'/'.self::ABANDONED)) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.repaired_by_hand'), 'repaired_by_hand');
        }

        if (! $this->goingBack()) {
            $this->rollback->refuseUnlessPossible($this->registrar->isRegistered());
        }
    }

    /** Before anything moves: only then can it tell which versions this process started on. */
    protected function stayOnLoadedVersions(): void
    {
        $marker = $this->storagePath === '' ? null : Swapping::read($this->vendorDir);
        $marker === null || Unfinished::reachMoved($this->vendorDir, $marker, true);
    }

    /**
     * Their `autoload.files` entries, out of Composer's map before they move. From
     * the command line the web server has that map compiled, and would go on
     * requiring files that are away, so it is told before anything moves.
     *
     * @param list<Change> $plan
     */
    protected function withdraw(array $plan): void
    {
        if ($this->swapper->guard($plan) && PHP_SAPI === 'cli' && $this->dropStaleCode !== null) {
            ($this->dropStaleCode)();
        }
    }

    /**
     * The marker, before anything moves. Never over another run's: that one's
     * packages are still half moved, and only its own journal can settle them.
     *
     * The autoloader is copied first: a full disk then fails with the forum still open.
     */
    protected function guard(string $direction, bool $copyAutoloader = true): void
    {
        // No storage, no run to come back to (unit tests of the steps).
        if ($this->storagePath === '') {
            $copyAutoloader && $this->copyAutoloader($direction === Swapping::FORWARD);

            return;
        }

        $runId = basename($this->workDir);
        $marker = Swapping::read($this->vendorDir);

        if (Swapping::present($this->vendorDir) && ($marker['run'] ?? null) !== $runId) {
            throw new \RuntimeException($this->translator->trans('flarum-extension-manager.api.run.swap_other_run', ['run' => (string) ($marker['run'] ?? '?')]));
        }

        if ($marker !== null && $marker['direction'] === Swapping::BACK && $direction === Swapping::FORWARD) {
            throw new \LogicException('A put-back is only ever carried on backwards.');
        }

        if ($copyAutoloader) {
            $this->copyAutoloader($direction === Swapping::FORWARD);
        }

        if (($marker['direction'] ?? null) !== $direction) {
            Swapping::begin($this->translator, $this->vendorDir, $this->storagePath, $runId, $direction);
        }
    }

    protected function copyAutoloader(bool $beforeTheSwap): void
    {
        try {
            AutoloaderCopy::take($this->vendorDir, $this->workDir, $beforeTheSwap);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $e->getMessage()]), 0, $e);
        }
    }

    protected function mark(string $flag): void
    {
        $path = $this->workDir.'/'.$flag;

        if (@file_put_contents($path, (string) time()) === false) {
            throw new \RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $path]));
        }
    }

    /**
     * Drop compiled code, remove the early bootstrap copy, then the marker:
     * the end of every finish and put-back, including one whose put.back was
     * written before it was cut off.
     */
    public function reopen(): void
    {
        // Before the marker goes: an FPM worker holding the old compiled class map would answer "class not found".
        if ($this->dropStaleCode !== null) {
            ($this->dropStaleCode)();
        }

        // The rebuild has pointed the files entry back at the package.
        @unlink(rtrim($this->vendorDir, '/').'/'.Swapper::EARLY_COPY);
        Swapping::end($this->translator, $this->vendorDir);
    }
}
