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

    /** @return array{code:int, lines:list<string>} */
    public static function of(string $storage, string $vendorDir, ?int $now = null): array
    {
        $now ??= time();
        $runs = StorageDir::of($storage).'/runs';
        $marker = Swapping::read($vendorDir);

        if ($marker === null && Swapping::present($vendorDir)) {
            return ['code' => self::STOPPED_MID_SWAP, 'lines' => ['A swap marker exists in vendor/ but cannot be read. Do not run composer until it is resolved; see the PHP error log.']];
        }

        $run = self::liveRun($runs, $marker['run'] ?? null);

        if ($run === null && $marker === null) {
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
            usort($records, fn (string $a, string $b) => (int) @filemtime($b) <=> (int) @filemtime($a));
            $ids = array_map(fn (string $f) => basename($f, '.json'), array_slice($records, 0, 1));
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
