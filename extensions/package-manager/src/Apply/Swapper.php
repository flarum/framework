<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Apply;

use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Work\AutoloadFiles;
use Flarum\Locale\TranslatorInterface;

/**
 * Swaps every package of a plan in one go, picking up where an interrupted swap stopped.
 *
 * All in one step: between the first swap and the autoloader rebuild, vendor/ is
 * ahead of the class map, and that interval must never span two requests.
 */
class Swapper
{
    public const OWN_PACKAGE = 'flarum/extension-manager';

    /** The early bootstrap's own `autoload.files` entry, which must survive every swap. */
    public const OWN_BOOTSTRAP = self::OWN_PACKAGE.'/bootstrap/web-reset.php';

    /** Where that entry points while a swap replaces this package itself (bootstrap/early.php). */
    public const EARLY_COPY = '.extension-manager-early.php';

    public function __construct(
        protected TranslatorInterface $translator,
        protected Applier $applier,
        protected string $vendorDir,
    ) {
    }

    /**
     * Flarum core last, so recovery needs the run's copies of it for as short a time as possible.
     *
     * @param list<Change> $plan
     * @return list<Change>
     */
    public static function order(array $plan): array
    {
        usort($plan, fn (Change $a, Change $b): int => (int) ($a->package === 'flarum/core') <=> (int) ($b->package === 'flarum/core'));

        return $plan;
    }

    /**
     * Safe to call again after an interruption: Applier::applyOne() skips what
     * the journal records as done and finishes the change a kill left in flight.
     *
     * @param list<Change> $plan
     * @return array{prunedFiles:bool}
     */
    public function swapAll(array $plan): array
    {
        $this->guard($plan);

        foreach (self::order($plan) as $change) {
            $this->applier->applyOne($change);
        }

        $pruned = AutoloadFiles::pruneMissing($this->vendorDir) !== [];
        $this->forgetCompiled($plan);

        return ['prunedFiles' => $pruned];
    }

    /**
     * After the last of them has moved, and before Composer rebuilds the map.
     * See AutoloadFiles::admit().
     *
     * @param list<Change> $plan
     * @param bool $here Composer will run in this process, which knows nothing of a package just added
     */
    public function admit(array $plan, bool $here = false): void
    {
        $packages = fn (array $changes): array => array_column(array_map(fn (Change $c): array => [$c->package, $c->relativePath()], array_filter($changes, fn (Change $c): bool => $c->package !== self::OWN_PACKAGE)), 1, 0);

        try {
            $files = AutoloadFiles::admit($this->vendorDir, $packages($plan));
        } catch (\RuntimeException $e) {
            throw new \RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $e->getMessage()]), 0, $e);
        }

        if (! $here) {
            return;
        }

        $added = AutoloadFiles::admit($this->vendorDir, $packages(array_filter($plan, fn (Change $c): bool => $c->op === Change::ADD)));

        foreach (array_intersect_key($files, $added) as $id => $file) {
            if (empty($GLOBALS['__composer_autoload_files'][$id])) {
                $GLOBALS['__composer_autoload_files'][$id] = true;
                require $file;
            }
        }
    }

    /**
     * Before the plan's packages move, either way: a request between two moves
     * must not require an `autoload.files` entry inside a package that is away.
     * Composer requires them before the early bootstrap runs, so they are
     * withdrawn, and this package's own entry points at a copy of it.
     *
     * The put-backs need it as much as the swap: once registered, the rebuild
     * has written every entry back.
     *
     * @param list<Change> $plan
     * @return bool whether Composer's map changed
     */
    public function guard(array $plan): bool
    {
        try {
            $redirected = $this->protectOwnBootstrap($plan);

            return AutoloadFiles::withdraw(
                $this->vendorDir,
                array_map(fn (Change $c): string => $c->relativePath(), $plan),
                rtrim($this->vendorDir, '/').'/'.self::OWN_BOOTSTRAP
            ) !== [] || $redirected;
        } catch (\RuntimeException $e) {
            throw new \RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $e->getMessage()]), 0, $e);
        }
    }

    /**
     * A plan that moves this package itself would leave its files entry pointing
     * into an absent folder between the two renames: point it at a copy of
     * bootstrap/early.php in vendor/ for the length of the swap.
     *
     * @param list<Change> $plan
     */
    public function protectOwnBootstrap(array $plan): bool
    {
        $own = array_values(array_filter($plan, fn (Change $c): bool => $c->package === self::OWN_PACKAGE));

        if ($own === []) {
            return false;
        }

        $copy = rtrim($this->vendorDir, '/').'/'.self::EARLY_COPY;
        $template = (string) @file_get_contents(dirname(__DIR__, 2).'/bootstrap/early.php');
        $source = str_replace('$trashName = null;', '$trashName = '.var_export($own[0]->trashName(), true).';', $template);

        // This package is away: the swap that moved it has left its copy here.
        if ($template === '' && is_file($copy)) {
            AutoloadFiles::redirect($this->vendorDir, self::OWN_BOOTSTRAP, self::EARLY_COPY);

            return true;
        }

        if (! str_contains($source, '$trashName = \'') || @file_put_contents($copy.'.tmp', $source) !== strlen($source) || ! @rename($copy.'.tmp', $copy)) {
            @unlink($copy.'.tmp');

            throw new \RuntimeException($copy);
        }

        AutoloadFiles::redirect($this->vendorDir, self::OWN_BOOTSTRAP, self::EARLY_COPY);

        return true;
    }

    /**
     * Recovery registers in-process right after the swap, on the new versions;
     * opcache must not hand it a swapped file's previous compiled version.
     *
     * @param list<Change> $plan
     */
    protected function forgetCompiled(array $plan): void
    {
        if (! function_exists('opcache_invalidate') || ! (bool) @ini_get('opcache.enable')) {
            return;
        }

        foreach ($plan as $change) {
            $dir = rtrim($this->vendorDir, '/').'/'.$change->relativePath();

            if (! is_dir($dir)) {
                continue;
            }

            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    @opcache_invalidate($file->getPathname(), true);
                }
            }
        }
    }
}
