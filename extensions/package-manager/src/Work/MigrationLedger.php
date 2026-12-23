<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\Database\Migrator;
use Flarum\Extension\Extension;
use Flarum\Extension\ExtensionManager;
use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;
use Throwable;

/**
 * Which database migrations an update ran, so undoing it can reverse them.
 *
 * Undo used to put the old CODE back over the new SCHEMA. Moving files is
 * all a rename can do, and a migration the update ran stays run: the older
 * version then boots against columns and tables it has never heard of, or
 * misses ones it needs. ClaudiusH asked the obvious question on 2026-10-07 —
 * "this should only be offered if the update did not include a migration,
 * right?" — and the honest answer was that the confirm box merely warned.
 *
 * So the update writes down what it ran, and undo reverses exactly those,
 * newest first, through each migration's own `down`. If any of them has no
 * down step, undo refuses before touching anything: old code on a newer
 * database is the outcome this exists to prevent.
 *
 * In TWO requests, and from COPIES. Found undoing Flarum rc.8 → nightly,
 * 2026-10-07: nightly's API middleware reads the `asset_revisions` table its
 * own migration creates, on every response. Reversing that migration inside
 * the undo request — which still has nightly's code loaded — dropped the
 * table out from under the response, and the undo answered 500 halfway. So
 * the first request only checks, puts the files back and restores the
 * version Flarum records; the reversal runs in the NEXT request, booted from
 * the restored code. That code no longer contains the new migration files,
 * which is why the update keeps a copy of each one it ran.
 *
 * Recorded in two halves so a run killed mid-step still knows: the "before"
 * state is saved once, before migrate runs, and the difference is taken after.
 */
class MigrationLedger
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $workDir,
    ) {
    }

    /** Before `flarum migrate`: what has already run, and the version Flarum records. Saved once. */
    public function before(ConnectionInterface $db): void
    {
        $path = $this->workDir.'/migrations.before.json';

        if (! is_file($path)) {
            $this->write($path, (string) json_encode([
                'migrations' => $this->current($db),
                // From the table, not the settings repository: see ComposerSteps::recordedVersion().
                'version' => $db->table('settings')->where('key', 'version')->value('value'),
            ]));
        }
    }

    /**
     * After it: what this update added, in the order it ran, with a copy of
     * each migration file so undo can still reach its down step later.
     */
    public function after(ConnectionInterface $db, ExtensionManager $extensions, string $vendorPath, ?array $scope = null): array
    {
        $before = $this->beforeState();
        $seen = array_flip(array_map(fn (array $m): string => $m['extension'].'|'.$m['migration'], $before['migrations']));
        $recorded = array_flip(array_map(fn (array $m): string => $m['extension'].'|'.$m['migration'], $this->ran()));
        $added = array_values(array_filter(
            $this->current($db),
            fn (array $m): bool => ! isset($seen[$m['extension'].'|'.$m['migration']])
                && ($scope === null || isset($scope[$m['extension'] ?? '']) || isset($recorded[$m['extension'].'|'.$m['migration']]))
        ));
        foreach ($added as $m) {
            $from = $this->liveDir($m['extension'], $extensions, $vendorPath).'/'.$m['migration'].'.php';
            $to = $this->copyDir($m['extension']).'/'.$m['migration'].'.php';
            @mkdir(dirname($to), 0775, true);
            @copy($from, $to);
        }

        $this->write($this->workDir.'/migrations.json', (string) json_encode($added, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $added;
    }

    /** @return list<array{migration:string, extension:?string}> what this update ran */
    public function ran(): array
    {
        return array_values((array) json_decode((string) @file_get_contents($this->workDir.'/migrations.json'), true));
    }

    /**
     * First request: refuse, changing nothing, unless every migration this
     * update ran can be reversed. Then leave the reversal
     * itself for the next request.
     *
     * @return bool whether a reversal is now pending
     */
    public function prepare(Migrator $migrator, ExtensionManager $extensions, string $vendorPath, ?ConnectionInterface $db = null): bool
    {
        /*
         * migrations.json is written only once a migrate succeeds. A migrate
         * that stopped at migration k of n left 1 to k-1 applied with no record
         * of them, and so did core's migrations run in the same request as its
         * swap when a later step failed. Then what ran is worked out again from
         * the table, now, while the new code (and so each migration's down())
         * is still in place to be copied.
         *
         * Only then, and only for what this update changed. The table also
         * holds whatever ran since: an extension enabled after the update
         * migrates too, and undoing the update must not reverse it. A record
         * from a migrate that finished is retained, with later deferred
         * migrations added only for packages this update changed.
         */
        if ($db !== null && ! $this->pending() && is_file($this->workDir.'/migrations.before.json')) {
            $this->after($db, $extensions, $vendorPath, $this->scope());
        }

        if ($this->ran() === []) {
            return false;
        }

        $this->downs($migrator, $extensions, $vendorPath);   // throws if any cannot be reversed
        touch($this->workDir.'/migrations.pending');

        return true;
    }

    /** The put-back that prepare() was for never started: nothing is to be reversed. */
    public function withdraw(): void
    {
        @unlink($this->workDir.'/migrations.pending');
    }

    public function pending(): bool
    {
        return is_file($this->workDir.'/migrations.pending');
    }

    /**
     * Second request, booted from the restored code: reverse what the update
     * ran, newest first.
     *
     * @return list<string> one line per migration reversed
     */
    public function finish(ConnectionInterface $db, Migrator $migrator, ExtensionManager $extensions, string $vendorPath): array
    {
        if (! $this->pending()) {
            return [];
        }

        $done = [];
        $stillRan = [];

        foreach ($this->downs($migrator, $extensions, $vendorPath) as [$m, $down]) {
            /*
             * Reversed by an earlier attempt that stopped further on. Running
             * its down() again would fail on what it already removed, and
             * every retry would stop at the same place.
             */
            $key = $m['extension'] ?? '';
            $stillRan[$key] ??= array_flip($migrator->getRepository()->getRan($m['extension']));

            if (! isset($stillRan[$key][$m['migration']])) {
                $done[] = $m['migration'];

                continue;
            }

            try {
                call_user_func($down, $db->getSchemaBuilder());
            } catch (Throwable $e) {
                throw new RuntimeException(
                    $this->translator->trans('flarum-extension-manager.api.migrations.undo_stopped', ['migration' => $m['migration'], 'error' => $e->getMessage()]).' '
                    .($done ? $this->translator->trans('flarum-extension-manager.api.migrations.already_reversed', ['list' => implode(', ', $done)]) : $this->translator->trans('flarum-extension-manager.api.migrations.none_reversed'))
                );
            }

            $migrator->getRepository()->delete($m['migration'], $m['extension']);
            $done[] = $m['migration'];
        }

        // Reversed once; a second undo of the same run has nothing left to do.
        @unlink($this->workDir.'/migrations.json');
        @unlink($this->workDir.'/migrations.pending');

        return array_map(fn ($name) => $this->translator->trans('flarum-extension-manager.api.migrations.reversed', ['migration' => $name]), $done);
    }

    /**
     * Each migration's down step, newest first, or a refusal naming the one
     * that has none.
     *
     * @return list<array{0: array{migration:string, extension:?string}, 1: callable}>
     */
    protected function downs(Migrator $migrator, ExtensionManager $extensions, string $vendorPath): array
    {
        $steps = [];

        foreach (array_reverse($this->ran()) as $m) {
            $copy = $this->copyDir($m['extension']);
            $dir = is_file($copy.'/'.$m['migration'].'.php') ? $copy : $this->liveDir($m['extension'], $extensions, $vendorPath);
            $migration = $migrator->resolve($dir, $m['migration']);

            if (! isset($migration['down']) || ! is_callable($migration['down'])) {
                throw new RefusedException(
                    $m['extension']
                        ? $this->translator->trans('flarum-extension-manager.api.migrations.irreversible_ext', ['migration' => $m['migration'], 'extension' => $m['extension']])
                        : $this->translator->trans('flarum-extension-manager.api.migrations.irreversible', ['migration' => $m['migration']]),
                    'irreversible_migration',
                    409
                );
            }

            $steps[] = [$m, $migration['down']];
        }

        return $steps;
    }

    /**
     * Through the settings repository, so a cache in front of the settings
     * table (Flarum's own for the request, or one such as fof/redis that
     * outlives it) learns the version too, and the restored code is not
     * told the database is newer than it is.
     *
     * Only with the forum closed (SwapFinisher::putBack()): on either side of the
     * move, files and version disagree and every page is "Update Flarum".
     */
    public function restoreVersion(SettingsRepositoryInterface $settings): void
    {
        if (($version = $this->versionBefore()) !== null) {
            $settings->set('version', $version);
        }
    }

    /** What Flarum recorded before the update, when the update has got that far. */
    public function versionBefore(): ?string
    {
        $version = $this->beforeState()['version'];

        return is_string($version) && $version !== '' ? $version : null;
    }

    /** Whole or not at all: a full disk must not leave half a list to undo from. */
    protected function write(string $path, string $json): void
    {
        $temp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (@file_put_contents($temp, $json) !== strlen($json) || ! @rename($temp, $path)) {
            @unlink($temp);

            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $path]));
        }
    }

    /** @return array{migrations: list<array{migration:string, extension:?string}>, version: ?string} */
    protected function beforeState(): array
    {
        $path = $this->workDir.'/migrations.before.json';
        $raw = is_file($path) ? json_decode((string) @file_get_contents($path), true) : [];

        // Read as "nothing had run before", an undo would reverse every migration
        // of the packages this update changed, back to their first.
        if (! is_array($raw)) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.read_failed', ['path' => $path]));
        }

        // A run recorded before the version was kept stored the bare list.
        return array_is_list($raw)
            ? ['migrations' => $raw, 'version' => null]
            : ['migrations' => (array) ($raw['migrations'] ?? []), 'version' => $raw['version'] ?? null];
    }

    /**
     * The extensions (and core, as '') whose packages this update changed,
     * from its plan. Extension ids as Flarum keys them in the migrations table.
     *
     * @return array<string, true>
     */
    protected function scope(): array
    {
        $plan = (array) json_decode((string) @file_get_contents($this->workDir.'/plan.json'), true);
        $scope = [];

        foreach ((array) ($plan['changes'] ?? []) as $change) {
            $package = (string) ($change['package'] ?? '');
            $scope[$package === 'flarum/core' ? '' : Extension::nameToId($package)] = true;
        }

        return $scope;
    }

    protected function liveDir(?string $extension, ExtensionManager $extensions, string $vendorPath): string
    {
        return $extension === null
            ? $vendorPath.'/flarum/core/migrations'
            : $extensions->getExtension($extension)?->getPath().'/migrations';
    }

    protected function copyDir(?string $extension): string
    {
        return $this->workDir.'/migrations/'.($extension ?? 'core');
    }

    /** @return list<array{migration:string, extension:?string}> */
    protected function current(ConnectionInterface $db): array
    {
        return $db->table('migrations')->orderBy('id')->get(['migration', 'extension'])
            ->map(fn ($row): array => ['migration' => (string) $row->migration, 'extension' => $row->extension !== null ? (string) $row->extension : null])
            ->values()->all();
    }
}
