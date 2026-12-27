<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Host\StorageDir;

/**
 * Whether an update is running, for a person or a script about to touch vendor/.
 *
 * Reads only files, so it answers when Flarum cannot boot: the swap marker in
 * vendor/, runs/live and, when that is missing (a run saved by an older version,
 * or a write that failed), the run records themselves. A run that is not
 * finished is reported as running even when nothing is moving it.
 */
class Status
{
    public const IDLE = 0;

    public const RUNNING = 1;

    /** Swapping with nothing working on it: the next web request finishes it. */
    public const STOPPED_MID_SWAP = 2;

    /** The forum could neither finish nor put back a swap: needs the procedure below. */
    public const STUCK = 3;

    /** Never "composer install" over the half-moved packages: it compares its own records, not the files, and may find nothing to do. */
    public const PROCEDURE = 'The PHP error log says why: usually a folder the web server cannot write, or a full disk. Put that right and load any page: it is tried again a minute after the last attempt. If that does not help, delete the vendor/ folder, then run "composer install" and "php flarum migrate" in the forum\'s folder.';

    /** @return array{code:int, lines:list<string>} */
    public static function of(string $storage, string $vendorDir, ?int $now = null): array
    {
        $now ??= time();
        $runs = StorageDir::of($storage).'/runs';
        $marker = Swapping::read($vendorDir);

        // The failure is noted before a risky attempt too: one may be under way.
        $settling = $marker !== null && self::stepRunning(StorageDir::of($storage).'/locks/'.$marker['run'].'.lock');

        if (($marker === null && Swapping::present($vendorDir)) || ($marker !== null && ! $settling && Swapping::failedRecently($vendorDir, $marker['storage']))) {
            return ['code' => self::STUCK, 'lines' => ['An update stopped halfway and could not be finished or undone automatically.', self::PROCEDURE]];
        }

        $run = self::liveRun($runs, $marker['run'] ?? null);

        if ($run === null && $marker === null) {
            // An undo, or a run whose record is behind, still holds its lock.
            if (self::anyLockHeld(StorageDir::of($storage).'/locks')) {
                return ['code' => self::RUNNING, 'lines' => ['An update or an undo is working right now. Do not touch vendor/ until it has finished.']];
            }

            return ['code' => self::IDLE, 'lines' => ['No update is running. vendor/ is safe to change.']];
        }

        $id = (string) ($run['id'] ?? $marker['run'] ?? '?');
        $working = self::stepRunning(StorageDir::of($storage).'/locks/'.$id.'.lock');
        $moved = (int) ($run['movedAt'] ?? 0);
        $items = (array) ($run['items'] ?? []);
        $index = (int) ($run['index'] ?? 0);

        $lines = [
            "Update $id is running: ".($run['phase'] ?? '?').(isset($items[$index]) ? ' → '.$items[$index] : '')
                .' (step '.min($index + 1, max(1, count($items))).' of '.max(1, count($items)).').',
            'Last moved '.($moved > 0 ? ($now - $moved).'s ago' : 'never').'; '
                .($working ? 'a step is working on it right now.' : 'no step is working on it at this moment.'),
        ];

        if ($marker !== null && ! $working) {
            $lines[] = 'Its files were being swapped when it stopped. The next web request to the forum finishes that (or puts it back). Do not run composer: load any page of the forum, then check again.';

            return ['code' => self::STOPPED_MID_SWAP, 'lines' => $lines];
        }

        $lines[] = $marker !== null
            ? 'Its files are being swapped right now (seconds). Do not touch vendor/.'
            : 'Do not run composer or touch vendor/ until it has finished. To carry it on from here: php flarum extension-manager:update --resume';

        return ['code' => self::RUNNING, 'lines' => $lines];
    }

    /** @return array<string,mixed>|null the unfinished run, from runs/live or else the newest record */
    protected static function liveRun(string $runs, ?string $preferred): ?array
    {
        $live = json_decode((string) @file_get_contents($runs.'/live'), true);
        $ids = array_filter([$preferred, is_array($live) ? ($live['id'] ?? null) : null], 'is_string');

        if ($ids === []) {
            $records = glob($runs.'/*.json') ?: [];
            usort($records, fn (string $a, string $b): int => (int) @filemtime($b) <=> (int) @filemtime($a));
            $ids = array_map(fn (string $f): string => basename($f, '.json'), array_slice($records, 0, 1));
        }

        foreach ($ids as $id) {
            if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
                continue;
            }

            $run = json_decode((string) @file_get_contents("$runs/$id.json"), true);

            if (is_array($run) && in_array($run['state'] ?? null, [Run::PENDING, Run::RUNNING], true)) {
                return $run;
            }
        }

        return null;
    }

    protected static function anyLockHeld(string $locks): bool
    {
        foreach (glob($locks.'/*.lock') ?: [] as $lock) {
            if (self::stepRunning($lock)) {
                return true;
            }
        }

        return false;
    }

    protected static function stepRunning(string $lockFile): bool
    {
        if (! is_file($lockFile) || ($handle = @fopen($lockFile, 'r')) === false) {
            return false;
        }

        $free = flock($handle, LOCK_EX | LOCK_NB);

        if ($free) {
            flock($handle, LOCK_UN);
        }

        fclose($handle);

        return ! $free;
    }
}
