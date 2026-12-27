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
 * Extension Manager itself is being replaced), and puts them back once every
 * package is in place, for the rebuild that then writes the whole map.
 */
class AutoloadFiles
{
    /** @return list<string> the files no longer required */
    public static function pruneMissing(string $vendorDir): array
    {
        return self::prune($vendorDir, false, fn (string $path): bool => ! is_file($path));
    }

    /**
     * Before the first package of a swap moves: drop the `autoload.files` entries
     * of every package in the plan, except the early bootstrap's own.
     *
     * @param list<string> $packageDirs vendor-relative directories, e.g. "acme/widget"
     * @return list<string> the files whose entries were dropped
     */
    public static function withdraw(string $vendorDir, array $packageDirs, string $keep): array
    {
        $vendorDir = rtrim($vendorDir, '/');
        $prefixes = array_map(fn (string $dir): string => $vendorDir.'/'.trim($dir, '/').'/', $packageDirs);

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
     * The entries of packages that are in place again, from their own composer.json.
     * The rebuild needs them: Composer itself calls functions such as
     * React\Promise\all(), and runs from this vendor/. Last in the list, so the
     * early bootstrap has answered a visitor before any of them is required.
     *
     * @param array<string, string> $packages vendor-relative directory by package name
     * @return array<string, string> the files, by Composer's identifier
     */
    public static function admit(string $vendorDir, array $packages): array
    {
        $vendorDir = rtrim($vendorDir, '/');
        $files = [];

        foreach ($packages as $name => $dir) {
            $manifest = json_decode((string) @file_get_contents("$vendorDir/$dir/composer.json"), true);

            foreach ((array) (is_array($manifest) ? ($manifest['autoload']['files'] ?? []) : []) as $path) {
                // As Composer spells it, and nothing that would need escaping in PHP.
                if (is_string($path) && preg_match('#^[\w./@+-]+$#D', $path) && is_file("$vendorDir/$dir/$path")) {
                    $files[md5("$name:$path")] = "/$dir/$path";
                }
            }
        }

        foreach (['autoload_static.php' => ["__DIR__ . '/..' . ", '/(public static \$files = array \(\n)(.*?)(^[ \t]*\);)/ms'], 'autoload_files.php' => ['$vendorDir . ', '/(return array\(\n)(.*?)(^\);)/ms']] as $map => [$base, $pattern]) {
            $file = $vendorDir.'/composer/'.$map;
            $php = @file_get_contents($file);

            if (! is_string($php) || $files === []) {
                continue;
            }

            $new = preg_replace_callback($pattern, function (array $m) use ($files, $base): string {
                foreach ($files as $id => $path) {
                    str_contains($m[2], "'$id'") || $m[2] .= "        '$id' => $base'$path',\n";
                }

                return $m[1].$m[2].$m[3];
            }, $php, 1);

            if (is_string($new) && $new !== $php) {
                self::write($file, $new, true);
            }
        }

        return array_map(fn (string $path): string => $vendorDir.$path, $files);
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
