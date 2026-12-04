<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Work;

/**
 * Keeps Composer's autoloader from requiring files a swap has moved.
 *
 * Composer requires every `autoload.files` entry on every request, before the
 * Extension Manager's early bootstrap, with no check that the file exists. A
 * swap therefore withdraws its packages' entries before anything moves, keeps
 * the bootstrap's own entry (pointed at a copy outside the package when the
 * Extension Manager itself is being replaced), and the rebuild at the end of
 * the swap writes the entries back for whatever is then installed.
 */
class AutoloadFiles
{
    /** @return list<string> the files no longer required */
    public static function pruneMissing(string $vendorDir): array
    {
        return self::prune($vendorDir, false, fn (string $path) => ! is_file($path));
    }

    /**
     * Before the first package of a swap moves: drop the `autoload.files` entries
     * of every package in the plan, except the early bootstrap's own. Composer
     * requires those files before the early bootstrap runs, so a swap cut off
     * after one of them moved would fail every request before recovery could
     * start. The rebuild at the end of the swap writes back what is installed.
     *
     * @param list<string> $packageDirs vendor-relative directories, e.g. "acme/widget"
     * @return list<string> the files whose entries were dropped
     */
    public static function withdraw(string $vendorDir, array $packageDirs, string $keep): array
    {
        $vendorDir = rtrim($vendorDir, '/');
        $prefixes = array_map(fn (string $dir) => $vendorDir.'/'.trim($dir, '/').'/', $packageDirs);

        return self::prune($vendorDir, true, function (string $path) use ($prefixes, $keep): bool {
            if ($path === $keep) {
                return false;
            }

            foreach ($prefixes as $prefix) {
                if (str_starts_with($path, $prefix)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Points one vendor-relative `autoload.files` entry at another file, e.g. the
     * early bootstrap at a copy outside the package a swap is about to move.
     * The rebuild after the swap writes the original entry back.
     */
    public static function redirect(string $vendorDir, string $from, string $to): void
    {
        $vendorDir = rtrim($vendorDir, '/');

        foreach (['autoload_static.php', 'autoload_files.php'] as $name) {
            $file = $vendorDir.'/composer/'.$name;
            $php = @file_get_contents($file);

            if (is_string($php) && str_contains($php, "'/".$from."'")) {
                self::write($file, str_replace("'/".$from."'", "'/".$to."'", $php), true);
            }
        }
    }

    /**
     * @param callable(string):bool $drop given each entry's absolute path
     * @param bool $strict throw when a rewrite cannot be written (the caller relies on it)
     * @return list<string>
     */
    protected static function prune(string $vendorDir, bool $strict, callable $drop): array
    {
        $vendorDir = rtrim($vendorDir, '/');
        $pruned = [];

        foreach (['autoload_static.php', 'autoload_files.php'] as $name) {
            $file = $vendorDir.'/composer/'.$name;
            $php = @file_get_contents($file);

            if (! is_string($php)) {
                continue;
            }

            $kept = preg_replace_callback(
                // One entry per line: 'hash' => <base> . '/path.php',
                // `__DIR__ . '/../..'` and `$baseDir` are the project root; the others vendor/.
                '/^[ \t]*\'[0-9a-f]{32}\'[ \t]*=>[ \t]*(__DIR__[ \t]*\.[ \t]*\'\/\.\.(?:\/\.\.)?\'|\$vendorDir|\$baseDir)[ \t]*\.[ \t]*\'([^\']+)\',[ \t]*\r?\n/m',
                function (array $m) use ($vendorDir, $drop, &$pruned): string {
                    $root = $m[1] === '$baseDir' || str_contains($m[1], '/../..');
                    $base = $root ? dirname($vendorDir) : $vendorDir;
                    $path = $base.$m[2];

                    if (! $drop($path)) {
                        return $m[0];
                    }

                    $pruned[] = $path;

                    return '';
                },
                $php
            );

            if (is_string($kept) && $kept !== $php) {
                self::write($file, $kept, $strict);
            }
        }

        return array_values(array_unique($pruned));
    }

    /** Written whole and renamed in, so a request never reads half of it. */
    protected static function write(string $file, string $php, bool $strict): void
    {
        $tmp = $file.'.em-'.bin2hex(random_bytes(4));

        if (@file_put_contents($tmp, $php) === strlen($php) && @rename($tmp, $file)) {
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($file, true);
            }

            return;
        }

        @unlink($tmp);

        if ($strict) {
            throw new \RuntimeException($file);
        }
    }
}
