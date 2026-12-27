<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Run\Run;
use Flarum\Locale\TranslatorInterface;
use RuntimeException;

/**
 * composer.json and composer.lock as they were before a run, put back.
 *
 * The plan phase lets Composer rewrite the lock (and composer.json, for an
 * install, a removal or a raised pin) long before a single file in vendor/
 * moves. Until the apply phase has finished, the new manifests describe a site
 * that does not exist yet. A run that stops before then and leaves them in
 * place hands the next run a lock that already says "new": that run saves it
 * as its own starting point, resolves "nothing changed" and reports the site
 * up to date while vendor/ still holds the old code. The update check reads
 * the same lock and agrees with it.
 */
class SavedManifests
{
    /**
     * The phases in which the new manifests are not yet true. From the
     * finalise phase on, every package is in place and Composer's record is
     * built from the new lock, so the lock is meant to stay; finishing up is
     * retried or rolled back, never re-planned.
     */
    public const BEFORE_LOCK_STAYS = ['plan', 'fetch', 'apply'];

    /**
     * Written in the run's work directory once its manifests have been put
     * back: the hash of each live file as the restore left it, without those a
     * later start left alone as somebody's edit. Removed before an attempt
     * changes them again (startFrom()).
     */
    public const RESTORED = 'manifests.restored';

    protected const FILES = ['composer.lock', 'composer.json'];

    /**
     * Saves the manifests before Composer may rewrite them, once. A retry starts
     * from what was saved: a resolve killed part-way can leave composer.json
     * edited and the lock half-way to new, and saving that as "before" is what a
     * rollback would then put back.
     */
    public static function startFrom(TranslatorInterface $translator, string $workDir, string $installPath): void
    {
        foreach (self::FILES as $file) {
            $live = $installPath.'/'.$file;
            $saved = $workDir.'/'.$file.'.before';

            if (is_file($saved)) {
                self::putBack($workDir, $installPath, [$file]);
            } elseif (! self::copy($live, $saved, is_file($live) ? fileperms($live) & 0777 : 0600)) {
                throw new RuntimeException($translator->trans('flarum-extension-manager.api.composer.save_before_resolve_failed', ['file' => $file]));
            }
        }

        // Last, before Composer writes: if this attempt is killed, an earlier one's
        // record would hide Undo (RunStore::putBackWhenStopped()) while the new
        // manifests are live.
        self::forget($translator, $workDir);

        // Its hashes are of an earlier attempt's manifests: see RunStore::lockHasChanged().
        @unlink($workDir.'/plan.json');
    }

    /**
     * Copy each saved manifest back over the live one, where they differ.
     *
     * The live file keeps its own mode, and the saved copy is left where it is:
     * the rollback reads it too.
     *
     * @param list<string> $only the manifests to consider
     * @return list<string> the files that were put back
     */
    public static function putBack(string $workDir, string $installPath, array $only = self::FILES): array
    {
        $done = [];

        foreach (array_intersect(self::FILES, $only) as $file) {
            $saved = $workDir.'/'.$file.'.before';
            $live = $installPath.'/'.$file;

            // By hash, which reads in small pieces: this also runs after a request has run out of memory.
            if (! is_file($saved) || self::hash($saved) === self::hash($live)) {
                continue;
            }

            $mode = @fileperms(is_file($live) ? $live : $saved);

            if (self::copy($saved, $live, $mode === false ? 0600 : $mode & 0777)) {
                $done[] = $file;
            }
        }

        return $done;
    }

    /**
     * Put back what a run that is failing left behind, and remember having
     * done it, so the next start does not do it again over somebody's later
     * edit. For a failure the run catches itself (ComposerSteps::doItem).
     *
     * @return list<string> the files that were put back
     */
    public static function restore(string $workDir, string $installPath): array
    {
        $done = self::putBack($workDir, $installPath);
        self::remember($workDir, self::hashes($installPath));

        return $done;
    }

    /**
     * Put back what a FAILED run left behind, before another run starts.
     *
     * A failure the run could catch has already done this itself and said so
     * (see restore()). Then a file is only put back if it is still exactly as
     * the restore left it, which only matters when the restore could not
     * write it: anything changed since, by the configuration screen or by
     * hand, is somebody's edit and is kept.
     *
     * Otherwise the run could not catch it: a queue worker killed mid-item, a
     * request cut off by the host, or a run that failed on a version of this
     * code that did not put anything back. Then each file is only put back if
     * it has not been written since the run stopped. A lock written after
     * that was most likely a `composer update` by hand, which is theirs to
     * keep along with the composer.json it read; a composer.json written
     * after that alone (a repository added on the configuration screen) is
     * kept while the lock still goes back.
     *
     * Either way it is done once: the files this puts back are remembered, and
     * a later start only touches one still exactly as this left it. An edit it
     * keeps is not remembered, so later starts leave it alone too.
     *
     * @return list<string> the files that were put back
     */
    public static function afterFailedRun(?Run $run, string $workDir, string $installPath): array
    {
        if ($run === null || $run->state !== Run::FAILED || ! in_array($run->phase, self::BEFORE_LOCK_STAYS, true)) {
            return [];
        }

        // The new lock describes what is in vendor/. As ComposerSteps::doItem().
        if (SwapFinisher::newFilesStand($workDir)) {
            return [];
        }

        clearstatcache();
        $left = self::remembered($workDir);
        $files = [];

        foreach (self::FILES as $file) {
            $live = $installPath.'/'.$file;

            if ($left !== null) {
                if (array_key_exists($file, $left) && self::hash($live) === $left[$file]) {
                    $files[] = $file;
                }

                continue;
            }

            $changed = @filemtime($live);

            if ($changed !== false && $changed > $run->movedAt) {
                if ($file === 'composer.lock') {
                    return [];
                }

                if (self::hash($live) !== self::hash($workDir.'/'.$file.'.before')) {
                    continue;
                }
            }

            $files[] = $file;
        }

        $done = self::putBack($workDir, $installPath, $files);
        self::remember($workDir, array_intersect_key(self::hashes($installPath), array_flip($files)) + ($left ?? []));

        return $done;
    }

    /**
     * Whether the restore recorded in the work directory left every saved
     * manifest as it was saved. Read from that record, not from the live
     * files, which may have been changed since (by a `composer update` run by
     * hand, say). False when no restore was recorded, or one of the files
     * could not be written.
     */
    public static function wereRestored(string $workDir): bool
    {
        $left = self::remembered($workDir);
        $saved = 0;

        foreach (self::FILES as $file) {
            if (! is_file($workDir.'/'.$file.'.before')) {
                continue;
            }

            $saved++;

            if ($left === null || ($left[$file] ?? null) !== self::hash($workDir.'/'.$file.'.before')) {
                return false;
            }
        }

        return $saved > 0;
    }

    /**
     * Drop the record of a restore, before the manifests are changed again.
     *
     * @throws RuntimeException when it is there and cannot be removed: a run
     *         that went on would leave the record saying the manifests were put
     *         back while it changes them
     */
    public static function forget(TranslatorInterface $translator, string $workDir): void
    {
        $record = $workDir.'/'.self::RESTORED;

        if (is_file($record) && ! @unlink($record)) {
            throw new RuntimeException($translator->trans('flarum-extension-manager.api.fs.remove_failed', ['path' => $record]));
        }
    }

    /** @return list<string> the manifests whose saved copy is not what is live */
    public static function differing(string $workDir, string $installPath): array
    {
        return array_values(array_filter(self::FILES, fn (string $file): bool => is_file($workDir.'/'.$file.'.before')
            && @file_get_contents($workDir.'/'.$file.'.before') !== @file_get_contents($installPath.'/'.$file)));
    }

    /**
     * Through a file beside it, renamed into place, so a reader never sees half
     * of one. Only its owner can read that file until it is complete:
     * composer.json can hold credentials, and copy() alone takes the umask's mode.
     */
    protected static function copy(string $from, string $to, int $mode): bool
    {
        $tmp = $to.'.extension-manager-'.bin2hex(random_bytes(3));
        $handle = @fopen($tmp, 'x');

        if ($handle === false) {
            return false;
        }

        fclose($handle);

        if (! @chmod($tmp, 0600) || ! @copy($from, $tmp) || ! @chmod($tmp, $mode) || ! @rename($tmp, $to)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    /** @return array<string,string|null> what the live manifests are now */
    public static function hashes(string $installPath): array
    {
        return self::hashAll($installPath);
    }

    /** @return array<string,string|null> what they were before the run, from its saved copies */
    public static function savedHashes(string $workDir): array
    {
        return self::hashAll($workDir, '.before');
    }

    /** @return array<string,string|null> */
    protected static function hashAll(string $dir, string $suffix = ''): array
    {
        $hashes = [];

        foreach (self::FILES as $file) {
            $hashes[$file] = self::hash($dir.'/'.$file.$suffix);
        }

        return $hashes;
    }

    /** @param array<string,string|null> $hashes see RESTORED */
    protected static function remember(string $workDir, array $hashes): void
    {
        @file_put_contents($workDir.'/'.self::RESTORED, json_encode($hashes));
    }

    /** @return array<string,string|null>|null null when no restore was ever done */
    protected static function remembered(string $workDir): ?array
    {
        $raw = @file_get_contents($workDir.'/'.self::RESTORED);
        $hashes = $raw === false ? null : json_decode($raw, true);

        return is_array($hashes) ? $hashes : null;
    }

    protected static function hash(string $path): ?string
    {
        return is_file($path) ? (@sha1_file($path) ?: null) : null;
    }
}
