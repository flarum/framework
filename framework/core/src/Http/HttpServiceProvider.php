<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http;

use Flarum\Discussion\Discussion;
use Flarum\Discussion\IdWithTransliteratedSlugDriver;
use Flarum\Discussion\Utf8SlugDriver;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Foundation\Config;
use Flarum\Http\Access\ScopeAccessTokenVisibility;
use Flarum\Http\Middleware\CheckCsrfToken;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\IdSlugDriver;
use Flarum\User\IdWithDisplayNameSlugDriver;
use Flarum\User\User;
use Flarum\User\UsernameSlugDriver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Arr;

class HttpServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton('flarum.http.csrfExemptPaths', function (): array {
            // 'mailWebhook' is authenticated by the provider's request signature,
            // not a session, so it cannot supply a CSRF token.
            return ['token', 'registration-token', 'mailWebhook'];
        });

        $this->container->bind(Middleware\CheckCsrfToken::class, function (Container $container): CheckCsrfToken {
            return new Middleware\CheckCsrfToken($container->make('flarum.http.csrfExemptPaths'));
        });

        $this->container->singleton('flarum.http.slugDrivers', function (): array {
            return [
                Discussion::class => [
                    'default' => IdWithTransliteratedSlugDriver::class,
                    'utf8' => Utf8SlugDriver::class,
                ],
                User::class => [
                    'default' => UsernameSlugDriver::class,
                    'id' => IdSlugDriver::class,
                    'id_with_display_name' => IdWithDisplayNameSlugDriver::class,
                ],
            ];
        });

        $this->container->singleton('flarum.http.selectedSlugDrivers', function (Container $container): array {
            $settings = $container->make(SettingsRepositoryInterface::class);

            $compiledDrivers = [];

            foreach ($container->make('flarum.http.slugDrivers') as $resourceClass => $resourceDrivers) {
                $driverKey = $settings->get("slug_driver_$resourceClass", 'default');

                $driverClass = Arr::get($resourceDrivers, $driverKey, $resourceDrivers['default']);

                $compiledDrivers[$resourceClass] = $container->make($driverClass);
            }

            return $compiledDrivers;
        });

        $this->container->bind(SlugManager::class, function (Container $container): SlugManager {
            return new SlugManager($container->make('flarum.http.selectedSlugDrivers'));
        });

        $this->container->bind(ReturnUrlValidator::class, function (Container $container): ReturnUrlValidator {
            return new ReturnUrlValidator($container->make(Config::class));
        });

        $this->container->singleton('flarum.http.access_token_types', function (): array {
            return [
                DeveloperAccessToken::class,
                RememberAccessToken::class,
                SessionAccessToken::class,
            ];
        });

        $this->container->singleton('flarum.http.session_token_checkers', function (): array {
            return [];
        });
    }

    public function boot(): void
    {
        $this->setAccessTokenTypes();

        AccessToken::registerVisibilityScoper(new ScopeAccessTokenVisibility(), 'view');
    }

    protected function setAccessTokenTypes(): void
    {
        foreach ($this->container->make('flarum.http.access_token_types') as $model) {
            AccessToken::setModel($model::$type, $model);
        }
    }
}
