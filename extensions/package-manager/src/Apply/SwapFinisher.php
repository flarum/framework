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
     * Loads every class of this package before anything is swapped.
     * Registration, the core bridge, Restore and whatever a failure reaches all
     * run in this process afterwards, and a run that replaces this package has
     * moved its files away by then: a hand-kept list missed a class Millwright's
     * copy of this needed, and its hand-over to this package failed at the
     * database step (2.1.0-beta.3 rehearsal, 2026-12-05).
     */
    public static function preload(): void
    {
        $src = dirname(__DIR__);
        $prefix = 'Flarum\\ExtensionManager\\';

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $name = $prefix.str_replace('/', '\\', substr($file->getPathname(), strlen($src) + 1, -4));
                class_exists($name) || interface_exists($name) || trait_exists($name) || enum_exists($name);
            }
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
     * @param \Closure(list<string>, string):void|null $putBack records a put-back
     *        (what was undone, why) before the guard comes down
     * @return array{prunedFiles:bool, bridged:?string}
     * @throws Reverted when it ended put back
     */
    public function finishOrPutBack(array $plan, ?\Closure $bridge = null, ?\Closure $putBack = null): array
    {
        try {
            return $this->finish($plan, $bridge);
        } catch (Reverted $e) {
            // The bridge's own migration-aware Restore already put files and database back.
            $this->mark(self::PUT_BACK);

            if ($putBack !== null) {
                $putBack($e->undone, $e->getMessage());
            }

            $this->reopen();

            throw $e;
        } catch (Throwable $e) {
            if ($this->bridgeStarted()) {
                throw $e;
            }

            throw new Reverted($e->getMessage(), $this->putBack($plan, $putBack === null ? null : fn (array $undone) => $putBack($undone, $e->getMessage())));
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
        if (! $this->registrar->isRegistered()) {
            try {
                AutoloaderCopy::take($this->vendorDir, $this->workDir);
            } catch (\RuntimeException $e) {
                throw new \RuntimeException($this->translator->trans('flarum-extension-manager.api.fs.write_failed', ['path' => $e->getMessage()]), 0, $e);
            }
        }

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
     * @param list<Change> $plan
     * @param \Closure(list<string>):void|null $done records it, before the guard comes down
     * @return list<string> what was put back
     */
    public function putBack(array $plan, ?\Closure $done = null): array
    {
        Swapping::back($this->translator, $this->vendorDir);
        $this->swapper->guard($plan);
        $undone = $this->rollback->run();

        try {
            $this->registrar->rebuild();
        } catch (Throwable $e) {
            // The restored tree is the one the copy describes.
            if (! AutoloaderCopy::putBack($this->vendorDir, $this->workDir)) {
                throw $e;
            }
        }

        $this->mark(self::PUT_BACK);

        if ($done !== null) {
            $done($undone);
        }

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

    /**
     * Drop compiled code, remove the early bootstrap copy, then the marker:
     * the end of every finish and put-back, including one whose put.back was
     * written before it was cut off.
     */
    public function reopen(): void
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
