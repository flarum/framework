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
    /** The early bootstrap's own `autoload.files` entry, which must survive every swap. */
    public const OWN_BOOTSTRAP = 'flarum/extension-manager/bootstrap/web-reset.php';

    public function __construct(
        protected TranslatorInterface $translator,
        protected Applier $applier,
        protected string $vendorDir,
    ) {
    }

    /**
     * Flarum core LAST: the step that swaps it is the one that brings the
     * database up to date.
     *
     * @param list<Change> $plan
     * @return list<Change>
     */
    public static function order(array $plan): array
    {
        usort($plan, fn (Change $a, Change $b) => (int) ($a->package === 'flarum/core') <=> (int) ($b->package === 'flarum/core'));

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
        // Composer requires `autoload.files` before the early bootstrap runs.
        AutoloadFiles::withdraw(
            $this->vendorDir,
            array_map(fn (Change $c) => $c->relativePath(), $plan),
            rtrim($this->vendorDir, '/').'/'.self::OWN_BOOTSTRAP
        );

        foreach (self::order($plan) as $change) {
            $this->applier->applyOne($change);
        }

        $pruned = AutoloadFiles::pruneMissing($this->vendorDir) !== [];
        $this->forgetCompiled($plan);

        return ['prunedFiles' => $pruned];
    }

    /**
     * This process registers in-process right after the swap; opcache must not
     * hand it a swapped file's previous compiled version.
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
