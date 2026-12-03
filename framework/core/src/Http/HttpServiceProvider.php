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
use Flarum\Foundation\MaintenanceMode;
use Flarum\Foundation\ReadOnlyMode;
use Flarum\Http\Access\ScopeAccessTokenVisibility;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\IdSlugDriver;
use Flarum\User\IdWithDisplayNameSlugDriver;
use Flarum\User\User;
use Flarum\User\UsernameSlugDriver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Arr;
use Psr\Http\Message\ServerRequestInterface;

class HttpServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton('flarum.http.csrfExemptPaths', function () {
            // 'mailWebhook' is authenticated by the provider's request signature,
            // not a session, so it cannot supply a CSRF token.
            return ['token', 'registration-token', 'mailWebhook'];
        });

        $this->container->bind(Middleware\CheckCsrfToken::class, function (Container $container) {
            return new Middleware\CheckCsrfToken($container->make('flarum.http.csrfExemptPaths'));
        });

        $this->container->singleton('flarum.http.read_only.routes', function () {
            $settingsKeys = ['maintenance_mode', ReadOnlyMode::EXEMPT_ADMINS_SETTING];

            return [
                'forum' => [
                    'login' => [null],
                    'logout' => [null],
                    'globalLogout' => [null],
                    'notifications.unsubscribe.confirm' => [null],
                    'mailWebhook' => [null],
                ],
                'api' => [
                    'token' => [null],
                    'sessions.delete' => [null],
                    'access-tokens.delete' => [null],
                    'discussions.read' => [null],
                    'discussions.update' => [ReadOnlyMode::onlyAttributes(['lastReadPostNumber'])],
                    'notifications.readAll' => [null],
                    'notifications.update' => [ReadOnlyMode::onlyAttributes(['isRead'])],
                    'users.update' => [ReadOnlyMode::onlyAttributes(['markedAllAsReadAt', 'preferences'])],
                    'users.notificationPreferences.reset' => [null],
                    // The advanced page sends its other settings along with the mode, and
                    // read-only mode is not a boundary for administrators, so they go too.
                    'settings' => [function (ServerRequestInterface $request, User $actor) use ($settingsKeys) {
                        $keys = array_keys((array) $request->getParsedBody());

                        return $actor->isAdmin() && array_intersect($keys, $settingsKeys) !== [];
                    }],
                ],
                'admin' => [],
            ];
        });

        $this->container->singleton('flarum.http.read_only.attributes', function () {
            // What the mail driver supports, the token list, and the `email:` user search.
            return ['canReceiveWebhooks', 'canProvisionWebhooks', 'canModerateAccessTokens', 'canEditUserCredentials'];
        });

        $this->container->singleton(ReadOnlyMode::class, function (Container $container) {
            return new ReadOnlyMode(
                $container->make(MaintenanceMode::class),
                $container->make(SettingsRepositoryInterface::class),
                $container,
                $container->make('flarum.http.read_only.routes'),
                $container->make('flarum.http.read_only.attributes'),
            );
        });

        $this->container->singleton('flarum.http.slugDrivers', function () {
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

        $this->container->singleton('flarum.http.selectedSlugDrivers', function (Container $container) {
            $settings = $container->make(SettingsRepositoryInterface::class);

            $compiledDrivers = [];

            foreach ($container->make('flarum.http.slugDrivers') as $resourceClass => $resourceDrivers) {
                $driverKey = $settings->get("slug_driver_$resourceClass", 'default');

                $driverClass = Arr::get($resourceDrivers, $driverKey, $resourceDrivers['default']);

                $compiledDrivers[$resourceClass] = $container->make($driverClass);
            }

            return $compiledDrivers;
        });

        $this->container->bind(SlugManager::class, function (Container $container) {
            return new SlugManager($container->make('flarum.http.selectedSlugDrivers'));
        });

        $this->container->singleton('flarum.http.access_token_types', function () {
            return [
                DeveloperAccessToken::class,
                RememberAccessToken::class,
                SessionAccessToken::class,
            ];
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
