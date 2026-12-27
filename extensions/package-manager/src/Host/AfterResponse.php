<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\ExtensionManager\Host;

use Flarum\Locale\LocaleManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/** Work at the very end of somebody's request, after they have their page where PHP can do that. */
class AfterResponse
{
    /** Whether PHP can let the visitor go first (PHP-FPM, LiteSpeed). Elsewhere they may wait for the work. */
    public static function canFinishEarly(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    public static function run(\Closure $work): void
    {
        register_shutdown_function(function () use ($work): void {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }

            ignore_user_abort(true);

            try {
                // What it writes is for the admin: not in the language of whoever came by.
                resolve(LocaleManager::class)->setLocale(resolve(SettingsRepositoryInterface::class)->get('default_locale', 'en'));

                $work();
            } catch (Throwable $e) {
                resolve(LoggerInterface::class)->error('[extension-manager] failed after a response: '.$e->getMessage(), ['exception' => $e]);
            }
        });
    }
}
