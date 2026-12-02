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
 * Reads only files, so it answers when Flarum cannot boot: storage/extension-manager/
 * runs/live (the running update, when it last moved, the process that last saved
 * it), the run's lock (held while a step is working) and swapping.json (files
 * being swapped). Used by `php flarum extension-manager:status`; when the forum
 * cannot boot, those files themselves are the answer.
 *
 * A `composer install` run by hand while an update was swapping files overwrites
 * the autoloader under it. Check this first.
 */
class Status
{
    public const IDLE = 0;

    public const RUNNING = 1;

    /** Swapping with nothing working on it: the next web request finishes it. */
    public const STOPPED_MID_SWAP = 2;

    /** @return array{code:int, lines:list<string>} */
    public static function of(string $storage, ?int $now = null): array
    {
        $now ??= time();
        $dir = StorageDir::of($storage);
        $live = json_decode((string) @file_get_contents($dir.'/runs/live'), true);
        $swapping = Swapping::runId($storage);
        $id = is_array($live) && is_string($live['id'] ?? null) ? $live['id'] : $swapping;

        if ($id === null || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            return ['code' => self::IDLE, 'lines' => ['No update is running. vendor/ is safe to change.']];
        }

        $run = json_decode((string) @file_get_contents($dir.'/runs/'.$id.'.json'), true);
        $run = is_array($run) ? $run : [];
        $working = self::stepRunning($dir.'/locks/'.$id.'.lock');
        $moved = (int) ($live['movedAt'] ?? $run['movedAt'] ?? 0);
        $items = (array) ($run['items'] ?? []);
        $index = (int) ($run['index'] ?? 0);

        $lines = [
            "Update $id is running: ".($run['phase'] ?? '?').(isset($items[$index]) ? ' → '.$items[$index] : '')
                .' (step '.min($index + 1, max(1, count($items))).' of '.max(1, count($items)).').',
            'Last moved '.($moved > 0 ? ($now - $moved).'s ago' : 'never').'; '
                .($working ? 'a step is working on it right now' : 'no step is working on it at this moment')
                .(isset($live['pid']) ? ' (last saved by process '.$live['pid'].').' : '.'),
        ];

        if ($swapping !== null && ! $working) {
            $lines[] = 'Its files were being swapped when it stopped. The next web request to the forum finishes that (or puts it back). Do not run composer: load any page of the forum, then check again.';

            return ['code' => self::STOPPED_MID_SWAP, 'lines' => $lines];
        }

        $lines[] = $swapping !== null
            ? 'Its files are being swapped right now (seconds). Do not touch vendor/.'
            : 'Do not run composer or touch vendor/ until it has finished. To carry it on from here: php flarum extension-manager:update --resume';

        return ['code' => self::RUNNING, 'lines' => $lines];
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
