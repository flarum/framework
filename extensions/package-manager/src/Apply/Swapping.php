<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Apply;

use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\Locale\TranslatorInterface;
use RuntimeException;

/**
 * The marker that says vendor/ may be ahead of Composer's autoloader.
 *
 * Kept in vendor/ itself, which the early bootstrap always knows (Composer's
 * registered loader), so a forum whose storage/ lives elsewhere is still
 * guarded. It names the run, the storage folder that run lives in, and the
 * direction a recovery must take: once a put-back has started, it is only ever
 * resumed backwards (finishing forwards over half-restored packages would mix
 * the two trees).
 */
class Swapping
{
    public const FILE = '.extension-manager-swapping.json';

    public const FORWARD = 'forward';

    public const BACK = 'back';

    public static function path(string $vendorDir): string
    {
        return rtrim($vendorDir, '/').'/'.self::FILE;
    }

    public static function begin(TranslatorInterface $translator, string $vendorDir, string $storage, string $runId, string $direction = self::FORWARD): void
    {
        /*
         * A failure recorded for an earlier swap says nothing about this one.
         * Cleared before the marker goes up, and in both places: this may be a
         * CLI run as another user, which would look for the flag somewhere
         * other than where the web server left it.
         */
        self::forgetFailure($vendorDir, $storage);

        self::write($translator, $vendorDir, ['run' => $runId, 'storage' => $storage, 'beside' => $storage === self::beside($vendorDir), 'direction' => $direction, 'since' => time()]);
    }

    public static function end(TranslatorInterface $translator, string $vendorDir): void
    {
        $path = self::path($vendorDir);
        @unlink($path);
        clearstatcache(true, $path);

        // A marker that stays would keep every request on "being updated".
        if (is_file($path)) {
            throw new RuntimeException($translator->trans('flarum-extension-manager.api.fs.remove_failed', ['path' => $path]));
        }
    }

    /** @return array{run:string, storage:string, direction:string}|null */
    public static function read(string $vendorDir): ?array
    {
        $path = self::path($vendorDir);
        clearstatcache(true, $path);

        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($path), true);
        $id = is_array($data) ? ($data['run'] ?? null) : null;

        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) || ! is_string($data['storage'] ?? null)) {
            return null;
        }

        return ['run' => $id, 'storage' => self::storage($vendorDir, $data['storage'], $id, ($data['beside'] ?? true) === true), 'direction' => ($data['direction'] ?? '') === self::BACK ? self::BACK : self::FORWARD];
    }

    /**
     * Where the run is for this process. Whoever wrote the marker may see the
     * same files under another path (a queue worker in a chroot, a container),
     * so a storage folder they had beside vendor/ is looked for beside it here.
     * The recorded path is not even tried then: open_basedir warns about it.
     *
     * @param bool $wasBeside true for a marker that does not say, written before 2.1.3.1
     */
    protected static function storage(string $vendorDir, string $recorded, string $runId, bool $wasBeside): string
    {
        $beside = self::beside($vendorDir);

        // vendor/ can be a link, and is then not beside storage/ by its real path.
        return $wasBeside && is_dir(StorageDir::of($beside).'/runs/'.$runId) ? $beside : $recorded;
    }

    protected static function beside(string $vendorDir): string
    {
        return dirname($vendorDir).'/storage';
    }

    /** Whether a marker file exists at all, readable or not. */
    public static function present(string $vendorDir): bool
    {
        clearstatcache(true, self::path($vendorDir));

        return is_file(self::path($vendorDir));
    }

    /**
     * Finishing and putting back both failed: the next requests do not each try
     * again. Kept where it can be written even when vendor/ cannot (the likeliest
     * reason settling failed): storage/, else the system's temporary folder.
     */
    public static function failed(string $vendorDir, ?string $storage = null): void
    {
        foreach (self::failedFlags($vendorDir, $storage) as $flag) {
            if (@touch($flag)) {
                return;
            }
        }
    }

    public static function forgetFailure(string $vendorDir, string $storage): void
    {
        foreach ([self::storageFlag($storage), self::tempFlag($vendorDir)] as $flag) {
            @unlink($flag);
        }
    }

    /**
     * A time ahead of the clock is not recent: it would never expire.
     */
    public static function failedRecently(string $vendorDir, ?string $storage = null, int $seconds = 60): bool
    {
        $now = time();

        foreach (self::failedFlags($vendorDir, $storage) as $flag) {
            clearstatcache(true, $flag);
            $time = @filemtime($flag);

            if ($time !== false && $time > $now - $seconds && $time <= $now) {
                return true;
            }
        }

        return false;
    }

    /**
     * The flag in storage/, and the shared temporary folder only when storage/
     * cannot be written: any account on the host can create a file there.
     *
     * @return list<string>
     */
    protected static function failedFlags(string $vendorDir, ?string $storage): array
    {
        if ($storage !== null) {
            $dir = StorageDir::of($storage);

            if (is_dir($dir) ? is_writable($dir) : is_writable(dirname($dir))) {
                return [self::storageFlag($storage)];
            }
        }

        return [self::tempFlag($vendorDir)];
    }

    protected static function storageFlag(string $storage): string
    {
        return StorageDir::of($storage).'/swap.failed';
    }

    protected static function tempFlag(string $vendorDir): string
    {
        return rtrim(sys_get_temp_dir(), '/').'/extension-manager-swap-'.md5($vendorDir).'.failed';
    }

    /** @param array<string,mixed> $data */
    protected static function write(TranslatorInterface $translator, string $vendorDir, array $data): void
    {
        $path = self::path($vendorDir);
        $json = (string) json_encode($data);
        $temp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';

        // Whole or not at all: a short write must never be renamed into place.
        if (@file_put_contents($temp, $json) !== strlen($json) || ! @rename($temp, $path)) {
            @unlink($temp);

            throw new RuntimeException($translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $path]));
        }
    }
}
