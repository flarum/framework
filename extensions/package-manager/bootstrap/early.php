<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

/*
 * The early bootstrap while an update replaces the Extension Manager itself.
 *
 * Copied to vendor/.extension-manager-early.php, and Composer's files entry
 * pointed at the copy, for the length of such a swap: between its two renames
 * the package is absent, and an entry inside it would fail every request before
 * recovery could run. Loads a whole copy of the package, from the run or from
 * vendor/, else answers "being updated". The rebuild points the entry back.
 * Only this run's copies count: the staged one, the exact trash name of the
 * version it replaces and, going back, the new version moved aside under that
 * name. And only a version that knows the marker: an older one would boot Flarum.
 */
(static function (): void {
    $prefix = 'Flarum\\ExtensionManager\\';
    // Written in by Swapper::protectOwnBootstrap().
    $trashName = null;
    $vendor = __DIR__.'/flarum/extension-manager';
    $candidates = [$vendor];
    $marker = json_decode((string) @file_get_contents(__DIR__.'/.extension-manager-swapping.json'), true);

    if (is_array($marker) && is_string($marker['storage'] ?? null) && is_string($marker['run'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $marker['run'])) {
        $staged = $trash = $aside = [];
        $names = ['extension-manager', 'millwright'];
        $beside = dirname(__DIR__).'/storage';
        // As Swapping::storage() does, which cannot be loaded yet.
        $holdsRun = ($marker['beside'] ?? true) === true && array_filter($names, static fn (string $name): bool => is_dir($beside.'/'.$name.'/runs/'.$marker['run'])) !== [];
        $storage = $holdsRun ? $beside : $marker['storage'];

        foreach ($names as $name) {
            $own = $storage.'/'.$name;
            $staged[] = $own.'/runs/'.$marker['run'].'/staging/flarum/extension-manager';

            if (is_string($trashName) && $trashName !== '' && ! str_contains($trashName, '/')) {
                $trash[] = $own.'/trash/'.$trashName;
                $aside[] = $own.'/trash/'.$trashName.'.rolledback';
            }
        }

        /*
         * While the marker is up, the copy in vendor/ may be half deleted (a move
         * across filesystems deletes its source file by file), so the copy this
         * swap is heading for comes first: the staged one going forwards, the old
         * one in the trash going back.
         */
        $candidates = ($marker['direction'] ?? '') === 'back'
            ? [...$trash, $vendor, ...$aside, ...$staged]
            : [...$staged, $vendor, ...$trash];

        // A copy whose move is still deleting its source is the whole one (Tree::copyMove()).
        usort($candidates, static fn (string $a, string $b): int => (int) is_file($b.'/.extension-manager-copied') <=> (int) is_file($a.'/.extension-manager-copied'));
    }

    foreach ($candidates as $dir) {
        if (! is_file($dir.'/bootstrap/web-reset.php') || ! is_file($dir.'/src/Run/Unfinished.php')) {
            continue;
        }

        if ($dir !== $vendor) {
            // Ahead of Composer's map, which points at the absent package.
            spl_autoload_register(static function (string $class) use ($dir, $prefix): void {
                if (str_starts_with($class, $prefix) && is_file($file = $dir.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php')) {
                    require $file;
                }
            }, true, true);
        }

        require $dir.'/bootstrap/web-reset.php';

        return;
    }

    if (PHP_SAPI !== 'cli') {
        http_response_code(503);
        header('Retry-After: 5');
        header('X-Extension-Manager: updating');
        echo 'This forum is being updated. It will be back in a few seconds.';
        exit;
    }
})();
