<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

use Flarum\Locale\TranslatorInterface;
use RuntimeException;

/**
 * Makes Composer's record and autoloader agree with the files a swap put in place.
 *
 * Needs no Flarum, database or container: Run\Unfinished uses it before Flarum boots.
 *
 * `install`, not `dump-autoload`: Composer builds the autoloader from its record
 * (vendor/composer/installed.json), so the record is synced from the lock first
 * and `install` then only rebuilds. The dry run must find nothing left to do;
 * if Composer would still change files, something disagrees and the caller
 * puts the swap back rather than letting Composer touch the tree.
 */
class Registrar
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected string $installPath,
        protected string $workDir,
        protected ComposerRunner $composer,
    ) {
    }

    /** Written once the record and autoloader agree with the swapped files. */
    public function isRegistered(): bool
    {
        return is_file($this->workDir.'/registered');
    }

    public function register(): string
    {
        $snapshot = $this->composer->inProcess() ? $this->snapshotAutoloader() : null;

        try {
            $this->registerWith($snapshot);
        } catch (\Throwable $e) {
            if ($snapshot !== null) {
                $this->restoreAutoloader($snapshot);
            }

            throw $e;
        }

        // Unrecorded, every later request would run Composer again to find out.
        $flag = $this->workDir.'/registered';
        if (@file_put_contents($flag, (string) time()) === false) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $flag]));
        }

        return $this->translator->trans('flarum-extension-manager.api.composer.registered');
    }

    /**
     * After the old packages are put back: the record from the restored lock,
     * then the autoloader. Record first, or `install` re-extracts the packages
     * just put back, with a Composer that lives in this same vendor/ (how an
     * update took wowcraft.online down).
     */
    public function rebuild(): void
    {
        (new InstalledRecord($this->translator, $this->installPath))->syncFromLock();
        $this->install();
        @unlink($this->workDir.'/registered');
    }

    protected function registerWith(?string $snapshot): void
    {
        (new InstalledRecord($this->translator, $this->installPath))->syncFromLock();

        $dry = $this->composer->run(['install', '--no-scripts', '--dry-run']);
        if ($dry['code'] !== 0) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.composer.composer_failed')."\n".$dry['output']);
        }

        $planned = InstalledRecord::plannedOperations($dry['output']);
        if ($planned > 0) {
            throw new RuntimeException(
                $this->translator->trans('flarum-extension-manager.api.composer.still_wants_changes', ['count' => $planned])."\n".$dry['output']
            );
        }

        if ($snapshot === null) {
            $this->install();

            return;
        }

        /*
         * In-process, the autoloader is written by THIS request, and a host that
         * kills it mid-write would leave vendor/composer half old, half new: every
         * page a fatal. The snapshot goes back on the way down, so a kill leaves
         * the autoloader as the swap left it, which Run\Unfinished finishes on the
         * next request.
         */
        $done = false;
        register_shutdown_function(function () use (&$done, $snapshot): void {
            // @phpstan-ignore booleanNot.alwaysTrue ($done is set by reference once the work completes)
            if (! $done) {
                $this->restoreAutoloader($snapshot);
            }
        });

        try {
            $this->install();
        } finally {
            $done = true;
        }
    }

    protected function install(): void
    {
        $result = $this->composer->run(['install', '--no-scripts']);

        if ($result['code'] !== 0) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.composer.composer_failed')."\n".$result['output']);
        }
    }

    /** Copy Composer's record and autoloader aside before an in-process install. */
    protected function snapshotAutoloader(): string
    {
        $dir = $this->workDir.'/register.before';
        $source = $this->installPath.'/vendor/composer';

        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.composer.autoloader_copy_failed'));
        }

        foreach ([...(glob($source.'/*.php') ?: []), $source.'/installed.json', $this->installPath.'/vendor/autoload.php'] as $file) {
            if (is_file($file) && ! copy($file, $dir.'/'.$this->snapshotName($file))) {
                throw new RuntimeException($this->translator->trans('flarum-extension-manager.api.composer.autoloader_copy_failed'));
            }
        }

        return $dir;
    }

    protected function restoreAutoloader(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $saved) {
            $name = basename($saved);
            $target = $name === 'autoload.php'
                ? $this->installPath.'/vendor/autoload.php'
                : $this->installPath.'/vendor/composer/'.substr($name, strlen('composer.'));

            self::replaceFile($saved, $target);
        }
    }

    /** Copy beside, then rename over: never a half-written file in place. */
    protected static function replaceFile(string $from, string $to): void
    {
        $tmp = $to.'.extension-manager-'.bin2hex(random_bytes(3));

        if (! @copy($from, $tmp) || ! @rename($tmp, $to)) {
            @unlink($tmp);
        }
    }

    protected function snapshotName(string $file): string
    {
        return basename(dirname($file)) === 'composer' ? 'composer.'.basename($file) : basename($file);
    }
}
