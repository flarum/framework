<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Flarum\ExtensionManager\Work\InProcess;
use Flarum\Locale\LocaleManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Drives a run that nobody has moved for AFTER_SECONDS, after the current
 * response has been sent, so the visitor waits for nothing. Only where PHP can
 * finish the response early (PHP-FPM, LiteSpeed). The run's lock keeps it from
 * doing an item another driver is doing.
 */
class Continuation
{
    /** Written by `extension-manager:update` in the run's folder: the command line drives it, or stopped it on purpose. */
    public const CLI_DRIVEN = 'cli-driven';

    /** How long a run sits still before a visitor's request carries it on. */
    public const AFTER_SECONDS = 30;

    /** How long one request spends on it, like StepJob's budget. */
    protected const BUDGET_SECONDS = 20;

    public function __construct(
        protected StepRunner $runner,
        protected LoggerInterface $log,
    ) {
    }

    /** The run to carry on, or null. One stat when nothing is being updated. */
    public static function due(string $runsDir, int $now): ?string
    {
        $live = $runsDir.'/live';

        if (! is_file($live)) {
            return null;
        }

        $state = json_decode((string) @file_get_contents($live), true);
        $state = is_array($state) ? $state : [];
        $id = $state['id'] ?? null;

        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) {
            return null;
        }

        // A pointer whose run is gone or over would send every request here for ever.
        $run = json_decode((string) @file_get_contents("$runsDir/$id.json"), true);
        if (! is_array($run) || ! in_array($run['state'] ?? null, [Run::PENDING, Run::RUNNING], true)) {
            self::clearPointer($live, $id);

            return null;
        }

        // Not a run the command line owns, nor one whose lock this web user cannot take.
        $lock = dirname($runsDir).'/locks/'.$id.'.lock';
        if (is_file("$runsDir/$id/".self::CLI_DRIVEN) || (is_file($lock) && ! is_writable($lock))) {
            return null;
        }

        // The last attempt counts as well as the last progress: an attempt that
        // fails before saving anything must not be repeated by every request.
        $since = max((int) ($state['movedAt'] ?? 0), (int) @filemtime($live.'.attempt'));

        return $now - $since > self::AFTER_SECONDS ? $id : null;
    }

    /** Only while it still names that run: a newer run may have replaced it meanwhile. */
    protected static function clearPointer(string $live, string $id): void
    {
        $now = json_decode((string) @file_get_contents($live), true);

        if (is_array($now) && ($now['id'] ?? null) === $id) {
            @unlink($live);
        }
    }

    public static function canFinishResponseEarly(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    public function afterResponse(string $id, string $runsDir): void
    {
        @touch($runsDir.'/live.attempt');

        register_shutdown_function(function () use ($id, $runsDir): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }

            ignore_user_abort(true);
            InProcess::raiseLimits();

            try {
                // The log is the admin's: not in the language of whoever came by.
                resolve(LocaleManager::class)->setLocale(resolve(SettingsRepositoryInterface::class)->get('default_locale', 'en'));
                $this->drive($id, time() + self::BUDGET_SECONDS, $runsDir);
            } catch (\Throwable $e) {
                // The response is already gone; the run's own record holds any step's failure.
                $this->log->error('[extension-manager] could not carry run '.$id.' on: '.$e->getMessage());
            }
        });
    }

    public function drive(string $id, int $until, ?string $runsDir = null): void
    {
        do {
            $run = $this->runner->step($id);

            // Another driver has it, or it waits for something a later request brings.
            if ($run->isFinished() || $this->runner->wasBusy() || $this->runner->wasWaiting() || $this->runner->needsWebRequest()) {
                return;
            }

            // The swap may run Composer in-process, which must not have been loaded from the old files.
            if ($run->phase === 'apply' && $this->composerIsLoaded()) {
                return;
            }

            // After the Extension Manager replaced itself this process holds the old
            // classes: Finishing up goes to the next request, as the update command hands off.
            if ($run->phase === 'finalise' && $runsDir !== null && self::replacesItself("$runsDir/$id/plan.json")) {
                return;
            }
        } while (time() < $until);
    }

    protected function composerIsLoaded(): bool
    {
        return class_exists(\Composer\Composer::class, false);
    }

    protected static function replacesItself(string $planFile): bool
    {
        $plan = json_decode((string) @file_get_contents($planFile), true);

        foreach ((array) (is_array($plan) ? ($plan['changes'] ?? []) : []) as $change) {
            if (is_array($change) && ($change['package'] ?? null) === \Flarum\ExtensionManager\Apply\Swapper::OWN_PACKAGE) {
                return true;
            }
        }

        return false;
    }
}
