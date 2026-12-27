<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Apply\Swapping;
use Flarum\ExtensionManager\Exception\RefusedException;
use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Work\MigrationLedger;
use Flarum\ExtensionManager\Work\SavedManifests;
use Flarum\Locale\TranslatorInterface;
use RuntimeException;

/**
 * Where a run's state lives between requests.
 *
 * Written atomically — a temp file plus a rename — because this is read by
 * one request while another is writing it. Every poll of the admin screen reads
 * this file, and every step writes it; a torn read would show a run that never
 * existed, and on a busy forum that would be common rather than rare.
 *
 * A file rather than a database row, deliberately. The whole design goal is that
 * progress survives a killed request on a host that gives no guarantees, and a
 * file with an fsync is the least machinery between an intention and the disk.
 * It also means the driver can be exercised with no Flarum and no database,
 * which is why phases 2 and 3 have real tests at all.
 */
class RunStore
{
    /** Names the run that ended last, until a process that can say so has: see takeEnded(). */
    public const ENDED = 'ended';

    protected const ID = '/^[A-Za-z0-9_-]{1,64}$/D';

    public function __construct(
        protected TranslatorInterface $translator,
        protected string $dir,
        protected ?string $vendorDir = null,
        protected ?string $installPath = null,
    ) {
    }

    /**
     * Flarum's version as Composer installed it, read from disk: a request
     * that started before a core update has the old Application::VERSION.
     * With the commit, since two builds of 2.x-dev share one version.
     *
     * Read as text: including it would need the compiled copy thrown away on every /state.
     */
    public static function coreVersion(string $vendorDir): ?string
    {
        $php = (string) @file_get_contents(rtrim($vendorDir, '/').'/composer/installed.php');

        if (! preg_match("/'flarum\\/core'\\s*=>\\s*array\\s*\\(([^()]*)/", $php, $core) || ! preg_match("/'pretty_version'\\s*=>\\s*'([^']+)'/", $core[1], $version)) {
            return null;
        }

        return $version[1].(preg_match("/'reference'\\s*=>\\s*'([^']+)'/", $core[1], $reference) ? '#'.$reference[1] : '');
    }

    /** Finished or failed, and not undone. */
    protected function hasEnded(Run $run): bool
    {
        return in_array($run->state, [Run::DONE, Run::FAILED], true);
    }

    public function undoable(Run $run): bool
    {
        return $this->hasEnded($run) && $this->reasonNotUndoable($run) === null;
    }

    /**
     * Why a finished or failed run cannot be undone, as the rollback request
     * refuses it; null when it can be, or when it is still going.
     */
    public function whyNotUndoable(Run $run): ?RefusedException
    {
        $reason = $this->hasEnded($run) ? $this->reasonNotUndoable($run) : null;

        return $reason === null ? null : new RefusedException($this->translator->trans('flarum-extension-manager.api.'.$reason[0]), $reason[1]);
    }

    /**
     * Only a run that left something to undo can be undone, and only while
     * Flarum is the version the run last saw: putting a run's files back after
     * the core has moved under it (by hand, say, which records no version)
     * puts extensions written for the old core onto the new one.
     *
     * @return array{string, string}|null the message's key and the refusal's type
     */
    protected function reasonNotUndoable(Run $run): ?array
    {
        $work = $this->dir().'/'.$run->id;

        // vendor/ was put right by hand since.
        if (is_file($work.'/'.SwapFinisher::ABANDONED)) {
            return ['run.repaired_by_hand', 'repaired_by_hand'];
        }

        if (! is_file($work.'/composer.lock.before') && ! is_file($work.'/journal.jsonl')) {
            return ['rollback.nothing_changed', 'nothing_to_roll_back'];
        }

        if (self::putBackWhenStopped($work)) {
            return ['rollback.put_back_when_stopped', 'nothing_to_roll_back'];
        }

        return ($run->state === Run::DONE ? $this->reasonNothingMoved($run) : null)
            ?? ($this->coreHasChanged($run) ? ['rollback.core_changed', 'core_changed'] : null)
            ?? ($this->lockHasChanged($run) ? ['rollback.lock_changed', 'manifests_changed'] : null);
    }

    /**
     * Undoing a finished run that moved no package only puts the manifests back,
     * so it must have changed what composer.json requires (Composer refreshing
     * the lock is not worth undoing), and nobody may have changed them since.
     *
     * @return array{string, string}|null
     */
    protected function reasonNothingMoved(Run $run): ?array
    {
        $plan = $this->readFor($run->id, 'plan.json');

        if (($plan['changes'] ?? null) !== []) {
            return null;
        }

        $live = $this->installPath === null ? null : SavedManifests::hashes($this->installPath);
        // Not recorded by a run of 2.1.0 or earlier.
        $left = $plan['manifests'] ?? $live;

        if (! is_array($left)) {
            return null;
        }

        if (($left['composer.json'] ?? null) === SavedManifests::savedHashes($this->dir().'/'.$run->id)['composer.json']) {
            return ['rollback.nothing_moved', 'nothing_to_roll_back'];
        }

        return $live !== null && $live !== $left
            ? ['rollback.manifests_changed', 'manifests_changed']
            : null;
    }

    protected function coreHasChanged(Run $run): bool
    {
        if ($this->vendorDir === null) {
            return false;
        }

        $recorded = @file_get_contents($this->path($run->id).'.core');
        $current = self::coreVersion($this->vendorDir);

        // A record without the commit was written before it was kept: the version alone.
        return ! is_string($recorded) || $current === null
            || ($recorded !== $current && (str_contains($recorded, '#') || $recorded !== strstr($current, '#', true)));
    }

    /**
     * Whether composer.lock was written again since the run: the saved one would
     * no longer describe what is in vendor/. Finding the saved one live is no
     * obstacle, as an undo that was cut off can have put it back already.
     */
    protected function lockHasChanged(Run $run): bool
    {
        $written = $this->readFor($run->id, 'plan.json')['manifests']['composer.lock'] ?? null;

        // Not recorded by a run of 2.1.0 or earlier, or one stopped before it had a plan.
        if ($this->installPath === null || $written === null) {
            return false;
        }

        $live = SavedManifests::hashes($this->installPath)['composer.lock'];

        return $live !== $written && $live !== SavedManifests::savedHashes($this->dir().'/'.$run->id)['composer.lock'];
    }

    /**
     * Stopped before anything in vendor/ moved, and both manifests have been
     * put back (by the run itself, or by the next start for a run that was
     * killed): nothing is left to undo. Undo would put the saved lock back
     * over whatever has been run since, with the files left as they are.
     */
    public static function putBackWhenStopped(string $workDir): bool
    {
        return ! is_file($workDir.'/journal.jsonl') && SavedManifests::wereRestored($workDir);
    }

    /** Whether this run's packages are moving, or have been moved or put back: what its files say, not its record. */
    public function filesMoved(string $id): bool
    {
        $work = $this->dir().'/'.$id;

        return is_file($work.'/'.SwapFinisher::PUT_BACK)
            || SwapFinisher::newFilesStand($work)
            || ($this->vendorDir !== null && (Swapping::read($this->vendorDir)['run'] ?? null) === $id);
    }

    public function dir(): string
    {
        return rtrim($this->dir, '/');
    }

    public function save(Run $run): void
    {
        $this->ensureDir();

        $path = $this->path($run->id);
        $temp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';

        $json = json_encode($run->toArray(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $handle = @fopen($temp, 'wb');

        if ($handle === false) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.state_write_failed', ['path' => $path]), 'file_unwritable', 500);
        }

        // A full disk truncates the write; renaming that into place would
        // replace a good state with half of one.
        $written = @fwrite($handle, (string) $json);
        fflush($handle);
        fsync($handle);
        fclose($handle);

        if ($json === false || $written !== strlen($json)) {
            @unlink($temp);

            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.state_write_failed', ['path' => $path]), 'file_unwritable', 500);
        }

        // What coreHasChanged() compares against.
        // Before the record: if this stops once that says finished, nothing comes back to add it.
        if ($this->vendorDir !== null && $run->isFinished() && ($core = self::coreVersion($this->vendorDir)) !== null) {
            @file_put_contents($path.'.core', $core);
        }

        // Before the record as well. A run already recorded as ended this way is only being reworded.
        if ($run->isFinished() && $this->load($run->id)?->state !== $run->state) {
            @file_put_contents($this->dir().'/'.self::ENDED, json_encode(['id' => $run->id, 'state' => $run->state, 'mark' => bin2hex(random_bytes(4))]), LOCK_EX);
        }

        // rename() is atomic, so a concurrent reader sees either the whole
        // previous state or the whole new one, and never a half-written file.
        if (! @rename($temp, $path)) {
            @unlink($temp);

            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.state_move_failed', ['path' => $path]), 'file_unwritable', 500);
        }

        $this->markLive($run);

        // Every run that reaches an end is in the history, from this one place.
        (new History(dirname(rtrim($this->dir, '/'))))->record($run);
    }

    /**
     * runs/live names the run still going, when it last moved and which process
     * last saved it, and is gone when none is: what Continuation and
     * extension-manager:status read, one stat when nothing is being updated.
     */
    protected function markLive(Run $run): void
    {
        $live = rtrim($this->dir, '/').'/live';

        if ($run->isFinished()) {
            $current = json_decode((string) @file_get_contents($live), true);

            if (is_array($current) && ($current['id'] ?? null) === $run->id) {
                @unlink($live);
            }

            return;
        }

        @file_put_contents($live.'.tmp', json_encode(['id' => $run->id, 'movedAt' => $run->movedAt, 'pid' => getmypid()]));
        @rename($live.'.tmp', $live);
    }

    public static function ended(string $dir): ?string
    {
        $marker = $dir.'/'.self::ENDED;

        return is_file($marker) ? ((string) @file_get_contents($marker) ?: null) : null;
    }

    /**
     * That run, handed to one caller only.
     *
     * @param string|null $mark only when it is still the one ended() answered with
     */
    public function takeEnded(?string $mark = null): ?Run
    {
        $marker = $this->dir().'/'.self::ENDED;
        $current = self::ended($this->dir());

        if ($current === null || ($mark !== null && $mark !== $current)) {
            return null;
        }

        $run = $this->markedRun($current);

        if ($run === null) {
            @unlink($marker);   // its record is gone, and never comes back

            return null;
        }

        // Not recorded (yet): the marker is written just before the record. Or an undo that still has the database to do.
        if (! $this->endedAs($run, $current) || (new MigrationLedger($this->translator, $this->dir().'/'.$run->id))->pending()) {
            return null;
        }

        // Still being recorded: a run that puts itself back only learns afterwards which step to blame.
        if ($this->driven($run)) {
            return null;
        }

        $run = $this->markedRun($current) ?? $run;

        $taken = $marker.'.'.bin2hex(random_bytes(4));

        // Only one process can move it. Where none can, saying nothing beats saying it on every request.
        if (! @rename($marker, $taken)) {
            return null;
        }

        // Replaced since it was read, by an end that may not be this process's to announce.
        if (@file_get_contents($taken) !== $current) {
            is_file($marker) ? @unlink($taken) : @rename($taken, $marker);

            return null;
        }

        @unlink($taken);

        return $run;
    }

    protected function markedRun(string $mark): ?Run
    {
        $id = json_decode($mark, true)['id'] ?? null;

        return is_string($id) && preg_match(self::ID, $id) ? $this->load($id) : null;
    }

    protected function driven(Run $run): bool
    {
        $lock = new RunLock($this->translator, dirname($this->dir()).'/locks');

        try {
            $held = $lock->acquire($run->id);
        } catch (RefusedException) {
            return false;   // nobody can drive it with that lock either
        }

        if ($held === null) {
            return true;
        }

        $lock->release($held);

        return false;
    }

    protected function endedAs(Run $run, string $mark): bool
    {
        return $run->state === (json_decode($mark, true)['state'] ?? null);
    }

    /** @return array{mode:string, packages:list<string>} what a run was asked to do */
    public function asked(string $id): array
    {
        $asked = $this->readFor($id, 'requested.json');

        return [
            'mode' => (string) ($asked['mode'] ?? 'update'),
            'packages' => array_values(array_filter((array) ($asked['packages'] ?? []), 'is_string')),
        ];
    }

    /** @return list<Change> what Composer planned for a run; empty before it has */
    public function changes(string $id): array
    {
        $rows = array_filter((array) ($this->readFor($id, 'plan.json')['changes'] ?? []), 'is_array');

        return array_map(fn (array $row): Change => Change::fromArray($row), array_values($rows));
    }

    /** @return array<string,mixed> a file from a run's folder */
    protected function readFor(string $id, string $file): array
    {
        $this->path($id);   // validates the id before it reaches a path
        $data = json_decode((string) @file_get_contents($this->dir().'/'.$id.'/'.$file), true);

        return is_array($data) ? $data : [];
    }

    /** @return list<array<string,mixed>> what changed recently, newest first */
    public function history(): array
    {
        return (new History(dirname(rtrim($this->dir, '/'))))->all();
    }

    public function load(string $id): ?Run
    {
        $path = $this->path($id);

        if (! is_file($path)) {
            return null;
        }

        $row = json_decode((string) file_get_contents($path), true);

        return is_array($row) ? Run::fromArray($row) : null;
    }

    /** The most recently started run, which is what the admin screen opens on. */
    public function latest(): ?Run
    {
        $runs = $this->all();

        return $runs === [] ? null : $runs[0];
    }

    /** @return list<Run> newest first */
    public function all(): array
    {
        if (! is_dir($this->dir)) {
            return [];
        }

        $runs = [];

        foreach (glob($this->dir.'/*.json') ?: [] as $file) {
            $row = json_decode((string) file_get_contents($file), true);

            if (is_array($row) && isset($row['id'])) {
                $runs[] = Run::fromArray($row);
            }
        }

        usort($runs, fn (Run $a, Run $b): int => $b->startedAt <=> $a->startedAt);

        return $runs;
    }

    /**
     * The run as the admin page sees it: its own state, plus what it was asked
     * to do, so the screen can say WHICH extension is being updated rather
     * than only how far along it is. Read from the run's work directory, which
     * sits beside its record.
     *
     * @return array<string,mixed>|null
     */
    public function present(?Run $run): ?array
    {
        if ($run === null) {
            return null;
        }

        $migrations = $this->readFor($run->id, 'migrations.json');
        $plan = $this->readFor($run->id, 'plan.json');
        $refusal = $this->whyNotUndoable($run);

        return $run->toArray() + $this->asked($run->id) + [
            // The database changes undoing would reverse; see MigrationLedger.
            'migrations' => array_values(array_map(fn ($m): string => (string) ($m['migration'] ?? ''), $migrations)),
            'abandoned' => array_values(array_filter((array) ($plan['abandoned'] ?? []), fn ($a): bool => is_array($a) && is_string($a['package'] ?? null))),
            'undoable' => $refusal === null && $this->hasEnded($run),
            // Not where there was nothing to undo, or where the run's own error says the same.
            'undoRefused' => $refusal === null || in_array($refusal->getType(), ['nothing_to_roll_back', 'repaired_by_hand'], true) ? null : $refusal->getMessage(),
        ];
    }

    public function forget(string $id): void
    {
        @unlink($this->path($id));
        @unlink($this->path($id).'.core');
    }

    protected function path(string $id): string
    {
        // Ids are generated, never taken from a request — but this is the
        // second place a name reaches the filesystem, so it is checked here too
        // rather than trusted because of where it came from.
        if (! preg_match(self::ID, $id)) {
            throw new RuntimeException("Refusing to build a path from run id: $id");
        }

        return rtrim($this->dir, '/').'/'.$id.'.json';
    }

    protected function ensureDir(): void
    {
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0775, true) && ! is_dir($this->dir)) {
            throw new RefusedException($this->translator->trans('flarum-extension-manager.api.run.dir_failed', ['path' => $this->dir]), 'file_unwritable', 500);
        }
    }
}
