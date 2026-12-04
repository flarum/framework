<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Flarum\Locale\TranslatorInterface;

/**
 * Stopping a run before any file has moved.
 *
 * The admin page drives steps back to back, so the run's lock is usually held
 * when Stop is pressed: the request is left in the run's folder and the next
 * step, by any driver, honours it before doing its item. Either way the run
 * ends failed ("stopped by …") with composer.json and composer.lock put back,
 * since working out what changes already rewrote them.
 */
class Stopping
{
    public const FILE = 'stop.requested';

    /** The phases in which nothing in vendor/ or the database has changed yet. */
    public const PHASES = ['plan', 'fetch'];

    public static function allowed(Run $run): bool
    {
        return ! $run->isFinished() && in_array($run->phase, self::PHASES, true);
    }

    public static function request(string $runsDir, string $id, string $name, string $base): void
    {
        @file_put_contents("$runsDir/$id/".self::FILE, (string) json_encode(['name' => $name, 'base' => $base]));
    }

    /** @return array{name:string, base:string}|null */
    public static function pending(string $runsDir, string $id): ?array
    {
        $data = json_decode((string) @file_get_contents("$runsDir/$id/".self::FILE), true);

        return is_array($data) && is_string($data['name'] ?? null) && is_string($data['base'] ?? null) ? $data : null;
    }

    /** Stops it now: put the manifests back and record who stopped it, where. */
    public static function stop(TranslatorInterface $translator, RunStore $store, Run $run, string $name, string $base): Run
    {
        @unlink($store->dir()."/{$run->id}/".self::FILE);

        foreach (['composer.json', 'composer.lock'] as $file) {
            $saved = $store->dir()."/{$run->id}/$file.before";

            if (is_file($saved)) {
                @copy($saved, "$base/$file");
            }
        }

        $item = $run->current();
        $where = $run->phase.($item !== null ? ' → '.$item : '');
        $stopped = $translator->trans('flarum-extension-manager.api.run.stopped_by', ['name' => $name]);
        $run = $run->failed($stopped, $where, time(), $translator->trans('flarum-extension-manager.api.run.failed_during', ['step' => $where, 'error' => $stopped]), $run->phase, $item);
        $store->save($run);

        return $run;
    }
}
