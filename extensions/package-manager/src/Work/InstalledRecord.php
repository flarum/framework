<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\ExtensionManager\Apply\AutoloaderCopy;
use Flarum\Locale\TranslatorInterface;
use RuntimeException;

/**
 * Brings Composer's record of what is installed into line with the lock.
 *
 * This exists so that the register step never makes Composer touch a file.
 *
 * Composer decides what to install by comparing composer.lock with
 * vendor/composer/installed.json — its own record — not with the disk. After
 * the staged apply the disk already matches the lock, but the record still
 * names the old versions, so a plain `composer install` re-extracts every
 * package this run changed.
 *
 * That re-extraction is not just slow, it can destroy the site. The Composer
 * The Extension Manager runs is the one in the site's own vendor/, so when an update
 * includes Composer's own dependencies (symfony/finder, symfony/console, the
 * polyfills) Composer deletes the code it is running on, dies halfway with
 * `Class "Symfony\Component\Finder\Finder" not found`, and leaves those
 * packages as empty directories. wowcraft.online went down exactly like that
 * on a 33-package update, 2026-10-02: every page a fatal from the autoloader
 * requiring polyfill-php85/bootstrap.php out of an emptied directory.
 *
 * With the record rewritten from the lock first, `install` finds nothing to do
 * and only regenerates the autoloader, which is the part the step needs.
 */
class InstalledRecord
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $installPath,
        /** The run's folder, for the archives it fetched from a git source; see fromSource(). */
        protected ?string $workDir = null,
    ) {
    }

    /** Rewrite installed.json from composer.lock. Returns the number of packages recorded. */
    public function syncFromLock(): int
    {
        $lock = $this->read($this->installPath.'/composer.lock');
        $recordPath = $this->installPath.'/vendor/composer/installed.json';
        $record = is_file($recordPath) ? $this->read($recordPath) : [];

        // Composer 1 wrote a bare list; 2 wraps it. Keep whatever extra keys
        // an existing entry carries, above all `install-path`, which a custom
        // installer can point outside vendor/<name>.
        $existing = [];
        foreach ($record['packages'] ?? (array_is_list($record) ? $record : []) as $entry) {
            if (isset($entry['name'])) {
                $existing[strtolower($entry['name'])] = $entry;
            }
        }

        $fromSource = $this->fromSource($existing);
        $packages = [];
        $devNames = [];

        foreach (['packages' => false, 'packages-dev' => true] as $section => $isDev) {
            foreach ($lock[$section] ?? [] as $locked) {
                $name = $locked['name'];
                $old = $existing[strtolower($name)] ?? [];

                $entry = $locked;
                // Composer recomputes this from `version` when it is absent; a
                // stale copy from the old entry would describe the wrong version.
                unset($entry['version_normalized']);
                $entry['installation-source'] = isset($locked['dist']) ? 'dist' : 'source';
                $entry['install-path'] = $old['install-path'] ?? '../'.$name;

                $archive = $fromSource[self::key($name, (string) ($locked['source']['reference'] ?? ''))] ?? null;

                // A folder with .git in it is a checkout, whatever was planned:
                // an undo can put one back at the very commit an archive had.
                if (! isset($locked['dist']) && $archive !== null && ! is_dir($this->packageDir($entry['install-path']).'/.git')) {
                    $entry['dist'] = $archive;
                    $entry['installation-source'] = 'dist';
                }

                $packages[] = $entry;

                if ($isDev) {
                    $devNames[] = $name;
                }
            }
        }

        $out = [
            'packages' => $packages,
            'dev' => $record['dev'] ?? true,
            'dev-package-names' => $devNames,
        ];

        $json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Written beside and renamed over, so a kill mid-write cannot leave
        // Composer a truncated record to misread.
        $tmp = $recordPath.'.extension-manager';
        if ($json === false || file_put_contents($tmp, $json."\n") === false || ! rename($tmp, $recordPath)) {
            @unlink($tmp);

            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.installed.rewrite_failed'));
        }

        return count($packages);
    }

    /**
     * What the record says about a package that has only a git source in the
     * lock, but that was installed from an archive of its commit (see
     * Plan\SourceArchive): `dist` from that zip, with no .git folder on disk.
     *
     * Recorded as `source`, the next `composer update` that moves it asks git
     * to update a folder that is not a checkout, and stops with "The .git
     * directory is missing". Recorded as `dist`, Composer replaces the folder,
     * as it would any archive. The dist carries no reference on purpose:
     * Composer compares it with the lock's, which has none, and a difference
     * would make every `composer install` reinstall the package. The commit
     * is in `source.reference`, and in the address.
     *
     * Known from this run's plan, from the record as it was before the swap
     * (a put-back restores those packages), and from the record as it is (a
     * later run leaves them alone), by package and commit.
     *
     * @param array<string,array<string,mixed>> $existing
     * @return array<string,array{type:string,url:string}> "name@commit" => dist
     */
    protected function fromSource(array $existing): array
    {
        $out = [];
        $before = $this->workDir === null ? [] : (array) json_decode((string) @file_get_contents($this->workDir.'/'.AutoloaderCopy::DIR.'/composer/installed.json'), true);

        foreach ([...array_values($existing), ...(array) ($before['packages'] ?? [])] as $entry) {
            if (is_array($entry) && ($entry['installation-source'] ?? null) === 'dist' && isset($entry['name'], $entry['dist']['url'], $entry['source']['reference'])
                && ! isset($entry['dist']['reference']) && ($entry['dist']['type'] ?? null) === 'zip') {
                $out[self::key((string) $entry['name'], (string) $entry['source']['reference'])] = ['type' => 'zip', 'url' => (string) $entry['dist']['url']];
            }
        }

        $plan = $this->workDir === null ? [] : (array) json_decode((string) @file_get_contents($this->workDir.'/plan.json'), true);

        foreach ((array) ($plan['sources'] ?? []) as $name => $source) {
            if (is_array($source) && ($source['from'] ?? null) === 'source' && isset($source['url'], $source['reference'])) {
                $out[self::key((string) $name, (string) $source['reference'])] = ['type' => 'zip', 'url' => (string) $source['url']];
            }
        }

        return $out;
    }

    /** Package and commit, in the case the archive's address uses. */
    protected static function key(string $name, string $reference): string
    {
        return strtolower($name).'@'.strtolower($reference);
    }

    /** Where Composer's record says a package lives, from vendor/composer. */
    protected function packageDir(string $installPath): string
    {
        return $this->installPath.'/vendor/composer/'.$installPath;
    }

    /**
     * How many operations `composer install --dry-run` output says it would
     * perform. Zero is the only safe answer for the register step.
     */
    public static function plannedOperations(string $dryRunOutput): int
    {
        if (! preg_match('/Package operations: (\d+) installs?, (\d+) updates?, (\d+) removals?/', $dryRunOutput, $m)) {
            return 0;
        }

        return (int) $m[1] + (int) $m[2] + (int) $m[3];
    }

    protected function read(string $path): array
    {
        $data = json_decode((string) @file_get_contents($path), true);

        if (! is_array($data)) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.read_failed', ['path' => $path]));
        }

        return $data;
    }
}
