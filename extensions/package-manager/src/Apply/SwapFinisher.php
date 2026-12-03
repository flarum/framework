<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Apply;

use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Work\Registrar;
use Flarum\Locale\TranslatorInterface;

/**
 * Takes a site from "swapping" to a state it can boot in: finished, or put back.
 *
 * The order is fixed: swap, rebuild the autoloader, bring the database up to
 * date for a core that moved, and only then reopen the forum (drop compiled
 * code, remove the marker). Once a put-back starts, the marker says so before
 * the first package moves, so an interrupted put-back is resumed backwards.
 */
class SwapFinisher
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected Swapper $swapper,
        protected Registrar $registrar,
        protected Rollback $rollback,
        protected string $vendorDir,
        protected ?\Closure $dropStaleCode = null,
    ) {
    }

    /**
     * Loads, before anything is swapped, the classes registration and the core
     * bridge use in the same process afterwards: a run that replaces this
     * package itself must not run half old, half new code.
     */
    public static function preload(): void
    {
        foreach ([
            Registrar::class, \Flarum\ExtensionManager\Work\InstalledRecord::class, \Flarum\ExtensionManager\Work\ComposerRunner::class,
            \Flarum\ExtensionManager\Work\InProcess::class, \Flarum\ExtensionManager\Work\AutoloadFiles::class, \Flarum\ExtensionManager\Work\MigrationLedger::class,
            \Flarum\ExtensionManager\Host\FlarumUpdater::class, \Flarum\ExtensionManager\Host\CoreVersion::class, \Flarum\ExtensionManager\Host\Opcache::class,
            \Flarum\ExtensionManager\Run\Reverted::class, Restore::class, Rollback::class, Tree::class, Journal::class, Swapping::class, Change::class,
        ] as $class) {
            class_exists($class);
        }
    }

    /**
     * @param list<Change> $plan
     * @param \Closure():string|null $bridge brings the database up to date for a
     *        core that moved; called after the rebuild and before the forum reopens
     * @return array{prunedFiles:bool, bridged:?string}
     */
    public function finish(array $plan, ?\Closure $bridge = null): array
    {
        $result = $this->swapper->swapAll($plan);

        if (! $this->registrar->isRegistered()) {
            $this->registrar->register();
        }

        $bridged = $bridge !== null ? $bridge() : null;
        $this->reopen();

        return $result + ['bridged' => $bridged];
    }

    /**
     * Every swapped package back from the trash, composer.json and composer.lock
     * back from the run's copies, then the autoloader rebuilt for them. Never
     * after the database has moved for a new core: that is Restore's job.
     *
     * @return list<string> what was put back
     */
    public function putBack(): array
    {
        Swapping::back($this->translator, $this->vendorDir);
        $undone = $this->rollback->run();
        $this->registrar->rebuild();
        $this->reopen();

        return $undone;
    }

    protected function reopen(): void
    {
        // Before the marker goes: an FPM worker holding the old compiled class map would answer "class not found".
        if ($this->dropStaleCode !== null) {
            ($this->dropStaleCode)();
        }

        Swapping::end($this->translator, $this->vendorDir);
    }
}
