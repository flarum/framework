<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Apply;

/**
 * Composer's record and autoloader as they were before a swap: vendor/composer/
 * (installed.json, installed.php, autoload_*.php, ClassLoader.php) and
 * vendor/autoload.php, copied into the run's folder before the first package
 * moves.
 *
 * A put-back restores exactly the tree this copy describes, so when Composer
 * cannot rebuild the autoloader afterwards (no network, a Composer that the
 * swap itself replaced), putting the copy back is the correct autoloader rather
 * than a guess.
 */
class AutoloaderCopy
{
    public const DIR = 'autoloader.before';

    public static function taken(string $workDir): bool
    {
        return is_file($workDir.'/'.self::DIR.'/complete');
    }

    /** False for the copy taken as an undo starts, of a run that swapped without taking one: it describes the newer tree. */
    public static function fromBeforeTheSwap(string $workDir): bool
    {
        return self::taken($workDir) && @file_get_contents($workDir.'/'.self::DIR.'/complete') !== 'late';
    }

    /** Taken once per run: a resumed swap must not copy its own half-swapped state. */
    public static function take(string $vendorDir, string $workDir, bool $beforeTheSwap = true): void
    {
        $copy = $workDir.'/'.self::DIR;

        if (self::taken($workDir)) {
            return;
        }

        @mkdir($copy.'/composer', 0775, true);

        foreach (glob(rtrim($vendorDir, '/').'/composer/*') ?: [] as $file) {
            if (is_file($file) && ! @copy($file, $copy.'/composer/'.basename($file))) {
                throw new \RuntimeException($copy.'/composer/'.basename($file));
            }
        }

        $autoload = rtrim($vendorDir, '/').'/autoload.php';

        if ((is_file($autoload) && ! @copy($autoload, $copy.'/autoload.php')) || @file_put_contents($copy.'/complete', $beforeTheSwap ? (string) time() : 'late') === false) {
            throw new \RuntimeException($copy);
        }
    }

    /** @return bool false when there is no whole copy to put back */
    public static function putBack(string $vendorDir, string $workDir): bool
    {
        $copy = $workDir.'/'.self::DIR;

        if (! self::taken($workDir)) {
            return false;
        }

        $vendorDir = rtrim($vendorDir, '/');

        foreach (glob($copy.'/composer/*') ?: [] as $file) {
            self::replace($file, $vendorDir.'/composer/'.basename($file));
        }

        if (is_file($copy.'/autoload.php')) {
            self::replace($copy.'/autoload.php', $vendorDir.'/autoload.php');
        }

        return true;
    }

    /** Copy beside, then rename over: a request never reads half a file. */
    protected static function replace(string $from, string $to): void
    {
        $tmp = $to.'.mw-'.bin2hex(random_bytes(3));

        if (! @copy($from, $tmp) || ! @rename($tmp, $to)) {
            @unlink($tmp);

            throw new \RuntimeException($to);
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($to, true);
        }
    }
}
