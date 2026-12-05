<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Apply;

use Flarum\ExtensionManager\Plan\Change;
use Flarum\ExtensionManager\Run\Reverted;
use Flarum\ExtensionManager\Work\Registrar;
use Flarum\Locale\TranslatorInterface;
use Throwable;

/**
 * Takes a site from "swapping" to a state it can boot in: finished, or put back.
 *
 * The order is fixed: swap, rebuild the autoloader, bring the database up to
 * date for a core that moved, and only then reopen the forum (drop compiled
 * code, remove the marker). The swap step and Run\Unfinished both go through
 * finishOrPutBack(), so they make the same decisions.
 */
class SwapFinisher
{
    /** Written before the core bridge migrates: from then on files are never put back over the database. */
    public const BRIDGE_STARTED = 'bridge.started';

    /** Written once a put-back is complete, before the marker goes: nothing may finish this run forwards again. */
    public const PUT_BACK = 'put.back';

    public function __construct(
        protected TranslatorInterface $translator,
        protected Swapper $swapper,
        protected Registrar $registrar,
        protected Rollback $rollback,
        protected string $vendorDir,
        protected string $workDir,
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
            self::class, Swapper::class, Registrar::class, \Flarum\ExtensionManager\Work\InstalledRecord::class, \Flarum\ExtensionManager\Work\ComposerRunner::class,
            \Flarum\ExtensionManager\Work\InProcess::class, \Flarum\ExtensionManager\Work\AutoloadFiles::class, \Flarum\ExtensionManager\Work\MigrationLedger::class,
            \Flarum\ExtensionManager\Host\FlarumUpdater::class, \Flarum\ExtensionManager\Host\CoreVersion::class, \Flarum\ExtensionManager\Host\Opcache::class,
            Reverted::class, Restore::class, Rollback::class, Tree::class, Journal::class, Swapping::class, Change::class,
        ] as $class) {
            class_exists($class);
        }
    }

    public function bridgeStarted(): bool
    {
        return is_file($this->workDir.'/'.self::BRIDGE_STARTED);
    }

    public function putBackDone(): bool
    {
        return is_file($this->workDir.'/'.self::PUT_BACK);
    }

    /**
     * Finish; on failure put everything back, unless the core bridge has started
     * (rethrown, marker left up: the next request finishes forwards).
     *
     * @param list<Change> $plan
     * @param \Closure():string|null $bridge
     * @return array{prunedFiles:bool, bridged:?string}
     * @throws Reverted when it ended put back
     */
    public function finishOrPutBack(array $plan, ?\Closure $bridge = null): array
    {
        try {
            return $this->finish($plan, $bridge);
        } catch (Reverted $e) {
            // The bridge's own migration-aware Restore already put files and database back.
            $this->mark(self::PUT_BACK);
            $this->reopen();

            throw $e;
        } catch (Throwable $e) {
            if ($this->bridgeStarted()) {
                throw $e;
            }

            throw new Reverted($e->getMessage(), $this->putBack());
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
        // Registered means every package is in place and the entries rebuilt: swapping
        // again would only withdraw the autoload.files entries the rebuild wrote.
        $result = $this->registrar->isRegistered()
            ? ['prunedFiles' => false]
            : $this->swapper->swapAll($plan);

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
     * after the core bridge has started: that is Restore's job.
     *
     * @return list<string> what was put back
     */
    public function putBack(): array
    {
        Swapping::back($this->translator, $this->vendorDir);
        $undone = $this->rollback->run();
        $this->registrar->rebuild();
        $this->mark(self::PUT_BACK);
        $this->reopen();

        return $undone;
    }

    protected function mark(string $flag): void
    {
        $path = $this->workDir.'/'.$flag;

        if (@file_put_contents($path, (string) time()) === false) {
            throw new \RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $path]));
        }
    }

    protected function reopen(): void
    {
        // Before the marker goes: an FPM worker holding the old compiled class map would answer "class not found".
        if ($this->dropStaleCode !== null) {
            ($this->dropStaleCode)();
        }

        // The rebuild has pointed the files entry back at the package.
        @unlink(rtrim($this->vendorDir, '/').'/'.Swapper::EARLY_COPY);
        Swapping::end($this->translator, $this->vendorDir);
    }
}
