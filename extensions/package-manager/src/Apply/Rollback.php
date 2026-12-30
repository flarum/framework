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
use Flarum\Locale\TranslatorInterface;
use RuntimeException;

/**
 * Undoes an apply by reading its journal backwards.
 *
 * It must work on a journal whose last entry is `begun` and not `done` —
 * that is the whole reason the journal is written before the act. That entry
 * describes a change that may have happened fully, partly, or not at all, and
 * the on-disk state is the only authority. So every step here is written to be
 * true whichever it was:
 *
 *   - restoring from the trash is skipped if the trash slot is empty
 *   - removing an added package is skipped if it is not there
 *   - a live directory is moved aside rather than deleted, even during a
 *     rollback, so a mistake here is still recoverable by hand
 *
 * Cost is proportional to the change, not the tree. Rolling back a
 * one-extension update moves one directory, which is why this works on a host
 * with a disk quota where copying vendor would not.
 */
class Rollback
{
    /**
     * @param ?string $installPath the forum root, when the manifests should be
     *        put back too. Optional so the recovery tests can exercise the
     *        filesystem half on a bare tree with no Composer project in it.
     */
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $vendorDir,
        protected string $trashDir,
        protected Journal $journal,
        protected ?string $installPath = null,
        protected ?string $savedManifests = null,
    ) {
    }

    /** @return list<Change> every package a put-back may move */
    public function changes(): array
    {
        return array_values(array_map(
            fn (array $entry): Change => Change::fromArray((array) $entry['change']),
            array_filter($this->journal->entries(), fn (array $entry): bool => isset($entry['change']))
        ));
    }

    /** @return list<string> those packages for the run's record, newest first */
    public function describe(): array
    {
        return array_map(fn (Change $change): string => $change->reversed()->describe($this->translator), array_reverse($this->changes()));
    }

    /**
     * Refuses, with nothing changed, when an old copy is gone or a folder cannot be moved.
     *
     * run() cannot tell a copy that is gone from a package the swap never reached,
     * and would put the old composer.lock over the new package.
     */
    public function refuseUnlessPossible(bool $registered): void
    {
        $gone = $blocked = [];

        // Once the new packages are registered, the old lock and the journal are what says how to go back.
        if ($registered && $this->savedManifests !== null) {
            foreach ([$this->savedManifests.'/composer.lock.before', $this->journal->path()] as $file) {
                is_file($file) || $gone[] = basename($file);
            }
        }

        foreach ($this->journal->entries() as $entry) {
            if (! isset($entry['change'])) {
                continue;
            }

            $change = Change::fromArray((array) $entry['change']);
            $live = $this->path($this->vendorDir, $change->relativePath());

            if ($this->wasAbsent($entry)) {
                $change->op === Change::REMOVE || array_push($blocked, $live, dirname($live));

                continue;
            }

            $stash = $this->path($this->trashDir, (string) ($entry['trash'] ?? $change->trashName()));
            // An undo by an earlier version, cut off after it restored this one.
            $restored = $change->op === Change::REMOVE ? is_dir($live) : $this->movedAside($change);

            if ($change->op !== Change::ADD && Journal::isDone($entry) && ! is_dir($stash) && ! $restored) {
                $gone[] = $change->package;
            }

            // A folder moved to another parent must itself be writable.
            array_push($blocked, $live, dirname($live), $stash);
        }

        if ($gone !== []) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.copies_gone', ['packages' => implode(', ', $gone)]), 'copies_gone');
        }

        array_push($blocked, $this->vendorDir, $this->vendorDir.'/composer', $this->trashDir);

        foreach (['composer.lock', 'composer.json'] as $file) {
            if ($this->installPath !== null && is_file($this->savedManifests.'/'.$file.'.before')) {
                $blocked[] = $this->installPath.'/'.$file;
            }
        }

        $blocked = array_values(array_unique(array_filter($blocked, fn (string $path): bool => file_exists($path) && ! is_writable($path))));

        if ($blocked !== []) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.rollback.not_writable', ['paths' => implode("\n", array_slice($blocked, 0, 10))]), 'not_writable');
        }
    }

    /**
     * @return list<string> what was undone, newest first
     */
    public function run(): array
    {
        /*
         * No early return on an empty journal.
         *
         * An empty journal means no FILES were moved. It does not mean nothing
         * changed: the plan phase runs Composer with --no-install, and Composer
         * rewrites composer.json and composer.lock the moment it succeeds —
         * before the journal has a single entry. A run that fails after that
         * point leaves the manifests describing a site that does not exist, and
         * returning early here left them that way while reporting that there
         * was nothing to undo.
         */
        $entries = $this->journal->entries();
        $undone = [];

        // Backwards: the last thing done is the first thing undone.
        foreach (array_reverse($entries) as $entry) {
            if (! isset($entry['change'])) {
                continue;
            }

            $change = Change::fromArray((array) $entry['change']);
            $trash = (string) ($entry['trash'] ?? $change->trashName());

            match (true) {
                $change->op === Change::ADD, $change->op === Change::REPLACE && $this->wasAbsent($entry) => $this->uninstall($change),
                $change->op === Change::REMOVE && $this->wasAbsent($entry) => null,
                $change->op === Change::REPLACE, $change->op === Change::REMOVE => $this->restore($change, $trash),
                default => throw new RuntimeException("Unknown change \"{$change->op}\" in the journal for {$change->package}"),
            };

            $undone[] = $change->reversed()->describe($this->translator);
        }

        foreach ($this->restoreManifests() as $line) {
            $undone[] = $line;
        }

        return $undone;
    }

    /**
     * Put composer.lock — and composer.json, if installing changed it — back.
     *
     * Without this a rollback is only half a rollback, and the half it leaves
     * out is the half that misleads. The plan phase runs `composer update
     * --no-install`, which rewrites the lock immediately; moving the files back
     * afterwards while leaving the lock claiming the new versions gives a site
     * whose record of itself is wrong. Nothing looks broken. The damage appears
     * at the NEXT update, when Composer diffs from a lock that says work was
     * done that was undone, and plans around packages it believes are already in
     * place.
     *
     * Copied rather than renamed, so a failure part-way leaves the saved copy
     * intact and this can simply be run again.
     *
     * @return list<string>
     */
    protected function restoreManifests(): array
    {
        if ($this->installPath === null || $this->savedManifests === null) {
            return [];
        }

        $done = [];

        foreach (['composer.lock', 'composer.json'] as $file) {
            $saved = $this->savedManifests.'/'.$file.'.before';

            if (! is_file($saved)) {
                // composer.json is only saved when the run was an install, so
                // its absence is the normal case rather than a problem.
                continue;
            }

            if (! @copy($saved, $this->installPath.'/'.$file)) {
                throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.rollback.put_back_failed', ['file' => $file, 'from' => $saved]));
            }

            $done[] = $this->translator->trans('flarum-extension-manager.api.rollback.restored', ['file' => $file]);
        }

        return $done;
    }

    /**
     * Whether the package had no folder in vendor/ before this change. Its
     * place in the trash can hold an earlier run's copy, which is not its own.
     *
     * @param array<string,mixed> $entry
     */
    protected function wasAbsent(array $entry): bool
    {
        return ($entry['absent'] ?? false) === true;
    }

    /** Put the stashed version back, discarding whatever is live. */
    protected function restore(Change $change, string $trashName): void
    {
        $live = $this->path($this->vendorDir, $change->relativePath());
        $stash = $this->path($this->trashDir, $trashName);

        // An earlier put-back copied the stash in across filesystems and was killed
        // deleting it: the live copy is the whole one, what is left of the stash is not.
        // A marker from the betas names no source, and they wrote one on forward copies
        // from staging too: it is the stash's copy only if the new version was moved
        // aside first, and what is left of the stash matches it.
        if (Tree::finishMove($stash, $live, fn (): bool => ($change->op === Change::REMOVE || $this->movedAside($change)) && $this->holds($live, $stash))) {
            return;
        }

        if (! is_dir($stash)) {
            /*
             * The interrupted case: the process died before the stash, so the
             * live copy is still the original and there is nothing to restore.
             * Doing nothing is correct — and touching the live directory here
             * would destroy the very thing being recovered.
             */
            return;
        }

        if (is_dir($live)) {
            // The new version. Moved aside, not deleted — see the class comment.
            $aside = $this->path($this->trashDir, $change->trashName().'.rolledback');
            Tree::delete($aside);

            if (! Tree::move($live, $aside)) {
                throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.rollback.move_aside_failed', ['path' => $live]));
            }
        }

        $this->ensureDir(dirname($live));
        // From a stash killed half way; its source has just been moved aside.
        @unlink($stash.'/'.Tree::COPIED);

        if (! Tree::move($stash, $live)) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.rollback.restore_failed', ['from' => $stash, 'to' => $live]));
        }
    }

    /** Whether this run's new version was moved aside: an earlier run's, left under the same name, is older than the journal. */
    protected function movedAside(Change $change): bool
    {
        $aside = $this->path($this->trashDir, $change->trashName().'.rolledback');
        clearstatcache();

        return is_dir($aside) && (int) @filectime($aside) >= (int) @filemtime($this->journal->path());
    }

    /** Whether every file left in $part is in $whole, the same. */
    protected function holds(string $whole, string $part): bool
    {
        if (! is_dir($part)) {
            return true;
        }

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($part, \FilesystemIterator::SKIP_DOTS)) as $item) {
            $there = $whole.substr($item->getPathname(), strlen($part));

            if ($item->isLink() ? @readlink($there) !== @readlink($item->getPathname()) : (! is_file($there) || md5_file($there) !== md5_file($item->getPathname()))) {
                return false;
            }
        }

        return true;
    }

    /** Take out a package that had no folder before this apply. */
    protected function uninstall(Change $change): void
    {
        $live = $this->path($this->vendorDir, $change->relativePath());

        if (! is_dir($live)) {
            // Never installed — the apply died before this step.
            return;
        }

        $aside = $this->path($this->trashDir, $change->trashName().'.rolledback');
        Tree::delete($aside);
        $this->ensureDir(dirname($aside));

        if (! Tree::move($live, $aside)) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.rollback.remove_failed', ['path' => $live]));
        }

        $this->tidyVendorDir(dirname($live));
    }

    /**
     * Remove the vendor namespace directory if this was the last package in it.
     *
     * Only when empty, and never above the vendor directory itself. rmdir
     * refuses a non-empty directory, so the check and the act cannot disagree
     * even if something is written between them.
     *
     * Cosmetic, and worth doing anyway: a rollback that promises to put
     * everything back the way it was should not leave an empty vendor/acme/
     * behind as evidence that it did not quite.
     */
    protected function tidyVendorDir(string $dir): void
    {
        $vendor = rtrim($this->vendorDir, DIRECTORY_SEPARATOR);

        if ($dir === $vendor || ! str_starts_with($dir, $vendor.DIRECTORY_SEPARATOR)) {
            return;
        }

        @rmdir($dir);
    }

    protected function path(string $base, string $relative): string
    {
        return rtrim($base, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$relative;
    }

    protected function ensureDir(string $dir): void
    {
        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.create_failed', ['path' => $dir]));
        }
    }
}
