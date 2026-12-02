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
 * All of them in one step, not one per step. Each swap is two renames, so fifty
 * take milliseconds; what took minutes was everything a step does around them.
 * One package per step left vendor/ part new and part old, behind an autoloader
 * that knew neither, for as long as the steps took: two minutes and 213 errors
 * on a live forum (2026-12-02), and for ever on a shared host whose next step
 * could not boot through the half-swapped extensions.
 *
 * Needs no Flarum, so Run\Unfinished can finish a swap at the start of a request.
 */
class Swapper
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected Applier $applier,
        protected string $vendorDir,
    ) {
    }

    /**
     * Flarum core LAST: the request that swaps it is the one that brings the
     * database up to date (Finaliser::bridgeCore).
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
        foreach (self::order($plan) as $change) {
            $this->applier->applyOne($change);
        }

        /*
         * Once, after all of them. A package with `autoload.files` that this swap
         * took away would otherwise kill every request inside Composer's
         * autoloader, the next step and its undo included. See AutoloadFiles.
         */
        $pruned = AutoloadFiles::pruneMissing($this->vendorDir) !== [];

        return ['prunedFiles' => $pruned];
    }
}
