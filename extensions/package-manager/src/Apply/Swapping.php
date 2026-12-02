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
 * Written before the first package is swapped, removed once Composer's record
 * and autoloader agree with the swapped files again. While it exists, every web
 * request starts in Run\Unfinished instead of booting Flarum: booting would load
 * a swapped extension's extend.php against the old class map, and a class that
 * was renamed or added is "not found" on every page (a live forum, 2026-12-02: 213
 * errors in the two minutes a 50-package update took to swap).
 *
 * One file, so the check costs a single stat on every request when nothing is
 * being updated.
 */
class Swapping
{
    public static function path(string $storage): string
    {
        return StorageDir::of($storage).'/swapping.json';
    }

    public static function begin(TranslatorInterface $translator, string $storage, string $runId): void
    {
        $path = self::path($storage);
        $temp = $path.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (! is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }

        if (@file_put_contents($temp, json_encode(['run' => $runId, 'since' => time()])) === false || ! @rename($temp, $path)) {
            @unlink($temp);

            throw new RuntimeException($translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $path]));
        }
    }

    public static function end(string $storage): void
    {
        @unlink(self::path($storage));
        @unlink(self::path($storage).'.failed');
    }

    /**
     * Finishing and putting back both failed. Remembered so the next requests
     * do not each try again: once a minute is enough to notice that somebody
     * ran `composer install` by hand.
     */
    public static function failed(string $storage): void
    {
        @touch(self::path($storage).'.failed');
    }

    public static function failedRecently(string $storage, int $seconds = 60): bool
    {
        $time = @filemtime(self::path($storage).'.failed');

        return $time !== false && $time > time() - $seconds;
    }

    /** The run whose swap is unfinished, or null when nothing is being swapped. */
    public static function runId(string $storage): ?string
    {
        $path = self::path($storage);
        clearstatcache(true, $path);

        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($path), true);
        $id = is_array($data) ? ($data['run'] ?? null) : null;

        return is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) ? $id : null;
    }
}
