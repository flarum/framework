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
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $dir,
        protected ?string $vendorDir = null,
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

    /**
     * Whether Undo may be offered for this run.
     *
     * Only for a finished or failed run, and only while Flarum is the version
     * the run last saw: putting a run's files back after the core has moved
     * under it (by hand, say, which records no version) puts extensions written
     * for the old core onto the new one.
     */
    public function undoable(Run $run): bool
    {
        if (! in_array($run->state, [Run::DONE, Run::FAILED], true)) {
            return false;
        }

        $work = $this->dir().'/'.$run->id;

        // Nothing was saved to go back to, or vendor/ was put right by hand since.
        if ((! is_file($work.'/composer.lock.before') && ! is_file($work.'/journal.jsonl')) || is_file($work.'/'.SwapFinisher::ABANDONED)) {
            return false;
        }

        if ($this->vendorDir === null) {
            return true;
        }

        $recorded = @file_get_contents($this->path($run->id).'.core');
        $current = self::coreVersion($this->vendorDir);

        // A record without the commit was written before it was kept: the version alone.
        return is_string($recorded) && $current !== null
            && ($recorded === $current || (! str_contains($recorded, '#') && $recorded === strstr($current, '#', true)));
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

        // What undoable() compares against, for the runs it is asked about; see there.
        // Before the record: nothing saves a finished run again.
        if ($this->vendorDir !== null && $run->isFinished() && ($core = self::coreVersion($this->vendorDir)) !== null) {
            @file_put_contents($path.'.core', $core);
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

        $this->path($run->id);   // validates the id before it reaches a path
        $manifest = json_decode((string) @file_get_contents(rtrim($this->dir, '/').'/'.$run->id.'/requested.json'), true);

        $migrations = json_decode((string) @file_get_contents(rtrim($this->dir, '/').'/'.$run->id.'/migrations.json'), true);
        $plan = json_decode((string) @file_get_contents(rtrim($this->dir, '/').'/'.$run->id.'/plan.json'), true);

        return $run->toArray() + [
            'packages' => array_values(array_filter((array) ($manifest['packages'] ?? []), 'is_string')),
            'mode' => (string) ($manifest['mode'] ?? 'update'),
            // The database changes undoing would reverse; see MigrationLedger.
            'migrations' => array_values(array_map(fn ($m): string => (string) ($m['migration'] ?? ''), (array) $migrations)),
            'abandoned' => array_values(array_filter((array) ($plan['abandoned'] ?? []), fn ($a): bool => is_array($a) && is_string($a['package'] ?? null))),
            'undoable' => $this->undoable($run),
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
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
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
