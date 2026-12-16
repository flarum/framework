<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Flarum\ExtensionManager\Apply\SwapFinisher;
use Flarum\ExtensionManager\Host\StorageDir;
use Flarum\ExtensionManager\Work\ComposerSteps;
use Flarum\Locale\TranslatorInterface;
use Throwable;

/**
 * Writes how a run's files ended up into its record, before the guard comes down:
 * after that no request enters recovery, so a kill would leave the record wrong.
 *
 * Never throws. The files decide whether the forum can reopen, and SwapFinisher's
 * flags already say how they ended up; whatever reads the run next goes by those.
 */
class SwapRecord
{
    public function __construct(
        protected TranslatorInterface $translator,
        protected RunStore $store,
        protected string $runId,
    ) {
    }

    public static function for(TranslatorInterface $translator, string $storagePath, string $vendorDir, string $runId): self
    {
        return new self($translator, new RunStore($translator, StorageDir::of($storagePath).'/runs', $vendorDir), $runId);
    }

    /**
     * The new files are in place: whoever drives the run next goes on to Finishing up.
     *
     * A run that failed mid-swap (its put-back could not even be started) carries on
     * too: left failed, its migrations would never run. Not one whose core bridge
     * started: that failure is the bridge's own, and Flarum's updater takes the
     * database the rest of the way.
     */
    public function finished(): void
    {
        $this->quietly(function (Run $run): ?Run {
            $work = $this->store->dir().'/'.$this->runId.'/';
            $bridged = is_file($work.SwapFinisher::BRIDGE_STARTED) || is_file($work.SwapFinisher::ABANDONED);

            if ($run->phase !== 'apply' || $run->current() !== ComposerSteps::SWAP || ! ($run->state === Run::RUNNING || ($run->state === Run::FAILED && ! $bridged))) {
                return null;
            }

            return $run->finalising(time(), $this->translator->trans('flarum-extension-manager.api.run.swap_finished_early'));
        });
    }

    /**
     * @param ?string $why what went wrong; null when an admin asked for it
     * @param list<string> $undone
     */
    public function putBack(?string $why, array $undone): void
    {
        $this->quietly(function (Run $run) use ($why, $undone): ?Run {
            if ($run->state === Run::ROLLBACK) {
                return null;
            }

            $list = ['undone' => implode(', ', $undone) ?: $this->translator->trans('flarum-extension-manager.api.run.nothing_to_undo')];

            if ($why === null || $run->state === Run::DONE) {
                return $run->rolledBack(time(), $this->translator->trans('flarum-extension-manager.api.run.rolled_back', $list));
            }

            $putBack = $this->translator->trans('flarum-extension-manager.api.run.put_back', $list);

            // It already says what failed.
            if ($run->state === Run::FAILED) {
                return $run->rolledBack(time(), $putBack);
            }

            $step = 'apply → '.ComposerSteps::SWAP;

            return $run->revertedAfter($why, $step, [
                $this->translator->trans('flarum-extension-manager.api.run.failed_during', ['step' => $step, 'error' => $why]),
                $putBack,
            ], time());
        });
    }

    /** @param \Closure(Run):?Run $change */
    protected function quietly(\Closure $change): void
    {
        try {
            $run = $this->store->load($this->runId);
            $changed = $run === null ? null : $change($run);

            if ($changed !== null) {
                $this->store->save($changed);
            }
        } catch (Throwable $e) {
            error_log("[extension-manager] could not record how {$this->runId} ended: ".$e->getMessage());
        }
    }
}
