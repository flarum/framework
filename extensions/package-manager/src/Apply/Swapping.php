<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Apply;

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

    public static function begin(TranslatorInterface $translator, string $vendorDir, string $storage, string $runId): void
    {
        self::write($translator, $vendorDir, ['run' => $runId, 'storage' => $storage, 'direction' => self::FORWARD, 'since' => time()]);
    }

    /** Persisted before the first package is put back. */
    public static function back(TranslatorInterface $translator, string $vendorDir): void
    {
        $current = self::read($vendorDir);

        if ($current !== null) {
            self::write($translator, $vendorDir, ['direction' => self::BACK] + $current);
        }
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

        return ['run' => $id, 'storage' => $data['storage'], 'direction' => ($data['direction'] ?? '') === self::BACK ? self::BACK : self::FORWARD];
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

    public static function failedRecently(string $vendorDir, ?string $storage = null, int $seconds = 60): bool
    {
        foreach (self::failedFlags($vendorDir, $storage) as $flag) {
            $time = @filemtime($flag);

            if ($time !== false && $time > time() - $seconds) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    protected static function failedFlags(string $vendorDir, ?string $storage): array
    {
        return array_values(array_filter([
            $storage !== null ? \Flarum\ExtensionManager\Host\StorageDir::of($storage).'/swap.failed' : null,
            rtrim(sys_get_temp_dir(), '/').'/extension-manager-swap-'.md5($vendorDir).'.failed',
        ]));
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
