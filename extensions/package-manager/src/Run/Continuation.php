<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Run;

use Flarum\ExtensionManager\Work\InProcess;
use Psr\Log\LoggerInterface;

/**
 * Carries an update on when nothing else is: no queue worker, and the admin
 * page that was driving it closed or stuck.
 *
 * An update used to move only while somebody watched it. On a host without a
 * worker, closing the tab, or a browser that stopped reaching the forum
 * ("7 unsuccessful communication attempts" on a shared host), left it where it
 * was. Now any web request that finds a run which has not moved for a while
 * drives it, AFTER its own response has gone out, so the visitor who triggers
 * it waits for nothing. The run's lock keeps this from ever doing the same item
 * as another driver.
 *
 * Only where the response can be finished early (PHP-FPM, LiteSpeed). Anywhere
 * else the visitor would wait for the update, so it does nothing there and the
 * admin page or a worker drives as before.
 */
class Continuation
{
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

        return $now - (int) ($state['movedAt'] ?? 0) > self::AFTER_SECONDS ? $id : null;
    }

    public static function canFinishResponseEarly(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    public function afterResponse(string $id): void
    {
        register_shutdown_function(function () use ($id): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }

            ignore_user_abort(true);
            InProcess::raiseLimits();

            try {
                $this->drive($id, time() + self::BUDGET_SECONDS);
            } catch (\Throwable $e) {
                // The response is already gone; the run's own record holds any step's failure.
                $this->log->error('[extension-manager] could not carry run '.$id.' on: '.$e->getMessage());
            }
        });
    }

    public function drive(string $id, int $until): void
    {
        do {
            $run = $this->runner->step($id);

            // Another driver has it, or it waits for something a later request brings.
            if ($run->isFinished() || $this->runner->wasBusy() || $this->runner->wasWaiting() || $this->runner->needsWebRequest()) {
                return;
            }
        } while (time() < $until);
    }
}
