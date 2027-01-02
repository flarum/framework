<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Settings;

use Flarum\Extension\SecurityAdvisoriesFetcher;
use Flarum\Forum\Branding\OpenAsApp;
use Flarum\Forum\Branding\PhoneHeaderLogo;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Mail\EmailLogo;
use Flarum\Settings\Event\Saving;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

class SettingsServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton('flarum.settings.default', fn (): Collection => self::defaults());
        $this->container->singleton('flarum.settings.default.extensions', fn (): Collection => new Collection());

        $this->container->singleton(MemoryCacheSettingsRepository::class, function (Container $container): MemoryCacheSettingsRepository {
            return new MemoryCacheSettingsRepository(
                new DatabaseSettingsRepository(
                    $container->make(ConnectionInterface::class)
                )
            );
        });

        $this->container->singleton(SettingsRepositoryInterface::class, function (Container $container): DefaultSettingsRepository {
            return new DefaultSettingsRepository(
                $container->make(MemoryCacheSettingsRepository::class),
                $container->make('flarum.settings.default')
            );
        });

        $this->container->alias(SettingsRepositoryInterface::class, 'flarum.settings');
    }

    /** @internal */
    public static function defaults(): Collection
    {
        return new Collection([
            'theme_primary_color' => '#4D698E',
            'theme_secondary_color' => '#4D698E',
            'color_scheme' => 'auto',
            'allow_user_color_scheme' => true,
            'disabled_color_schemes' => '[]',
            'mail_format' => 'multipart',
            EmailLogo::HEIGHT_KEY => (string) EmailLogo::DISPLAY_HEIGHT,
            'app_icon_background' => '#ffffff',
            OpenAsApp::SETTING => true,
            'app_start_page' => '',
            'mail_suppress_bounced' => false,
            // @todo: when this becomes true, take PhoneTitleRow out of its own
            // chunk (see watchPhoneTitleRow() in ForumApplication.tsx).
            PhoneHeaderLogo::SETTING => false,
            'fontawesome_source' => 'local',
            'fontawesome_forced_style' => '',
            'maintenance_mode' => 'none',
            'show_language_selector' => true,
            'show_theme_selector' => true,
            'slug_driver_Flarum\Discussion\Discussion' => 'default',
            'slug_driver_Flarum\User\User' => 'default',
            'search_driver_Flarum\User\User' => 'default',
            'search_driver_Flarum\Discussion\Discussion' => 'default',
            'search_driver_Flarum\Group\Group' => 'default',
            'search_driver_Flarum\Post\Post' => 'default',
            'search_driver_Flarum\Http\AccessToken' => 'default',
            'pgsql_search_configuration' => 'english',
            'search_cjk_mode' => false,
            'search_min_length' => 3,
            SecurityAdvisoriesFetcher::CHECK_DAILY_SETTING => true,
            SecurityAdvisoriesFetcher::NOTIFY_ADMINS_SETTING => false,
        ]);
    }

    public function boot(Dispatcher $events, SettingsValidator $settingsValidator): void
    {
        $events->listen(
            Saving::class,
            function (Saving $event) use ($settingsValidator): void {
                $settingsValidator->assertValid($event->settings);
            }
        );
    }
}
