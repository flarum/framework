<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum;

use Flarum\Extension\Event\Disabled;
use Flarum\Extension\Event\Enabled;
use Flarum\Formatter\Formatter;
use Flarum\Forum\Branding\Branding;
use Flarum\Forum\Branding\Listener\ForgetOutdatedSplashScreens;
use Flarum\Forum\Branding\Listener\RedrawAppIcon;
use Flarum\Forum\OpenSearch\OpenSearchDescription;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Foundation\ErrorHandling\ContentNegotiationFormatter;
use Flarum\Foundation\ErrorHandling\JsonApiFormatter;
use Flarum\Foundation\ErrorHandling\Registry;
use Flarum\Foundation\ErrorHandling\Reporter;
use Flarum\Foundation\ErrorHandling\ViewFormatter;
use Flarum\Foundation\ErrorHandling\WhoopsFormatter;
use Flarum\Foundation\Event\ClearingCache;
use Flarum\Foundation\MaintenanceMode;
use Flarum\Frontend\AddLocaleAssets;
use Flarum\Frontend\AddTranslations;
use Flarum\Frontend\AssetManager;
use Flarum\Frontend\Assets;
use Flarum\Frontend\ColorSchemes;
use Flarum\Frontend\Compiler\Source\SourceCollector;
use Flarum\Frontend\DarkBodyBackground;
use Flarum\Frontend\Frontend;
use Flarum\Frontend\RecompileFrontendAssets;
use Flarum\Http\Middleware as HttpMiddleware;
use Flarum\Http\Middleware\CheckForMaintenanceMode;
use Flarum\Http\Middleware\FrameAncestorsHeader;
use Flarum\Http\Middleware\HandleErrors;
use Flarum\Http\Middleware\ResolveRoute;
use Flarum\Http\RouteCollection;
use Flarum\Http\RouteHandlerFactory;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\LocaleManager;
use Flarum\Settings\Event\Saved;
use Flarum\Settings\Event\Saving;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Laminas\Stratigility\MiddlewarePipe;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

class ForumServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->extend(UrlGenerator::class, function (UrlGenerator $url, Container $container): UrlGenerator {
            return $url->addCollection('forum', $container->make('flarum.forum.routes'));
        });

        $this->container->singleton('flarum.forum.routes', function (Container $container): RouteCollection {
            $routes = new RouteCollection;
            $this->populateRoutes($routes, $container);

            return $routes;
        });

        $this->container->afterResolving('flarum.forum.routes', function (RouteCollection $routes, Container $container): void {
            $this->setDefaultRoute($routes, $container);
        });

        $this->container->singleton('flarum.forum.middleware', function (): array {
            return [
                HttpMiddleware\InjectActorReference::class,
                'flarum.forum.error_handler',
                HttpMiddleware\ParseJsonBody::class,
                HttpMiddleware\CollectGarbage::class,
                HttpMiddleware\StartSession::class,
                HttpMiddleware\RememberFromCookie::class,
                HttpMiddleware\AuthenticateWithSession::class,
                HttpMiddleware\SetLocale::class,
                'flarum.forum.route_resolver',
                'flarum.forum.check_for_maintenance',
                HttpMiddleware\CheckCsrfToken::class,
                HttpMiddleware\RefusePrecognitiveRequests::class,
                HttpMiddleware\ShareErrorsFromSession::class,
                HttpMiddleware\FlarumPromotionHeader::class,
                HttpMiddleware\ReferrerPolicyHeader::class,
                HttpMiddleware\ContentTypeOptionsHeader::class,
                'flarum.forum.frame_ancestors',
            ];
        });

        $this->container->singleton('flarum.forum.frame_ancestors_routes', function (): array {
            return [];
        });

        $this->container->bind('flarum.forum.frame_ancestors', function (Container $container): FrameAncestorsHeader {
            $policies = $container->make('flarum.forum.frame_ancestors_routes');

            // The homepage is registered as 'default' with another route's handler (see setDefaultRoute()); give it that route's policy too.
            if ($policies && ! array_key_exists('default', $policies)) {
                $defaultPath = $container->make('flarum.settings')->get('default_route');
                $shownRoute = $container->make('flarum.forum.routes')->getRouteData()[0]['GET'][$defaultPath]['name'] ?? 'index';

                if (array_key_exists($shownRoute, $policies)) {
                    $policies['default'] = $policies[$shownRoute];
                }
            }

            return new FrameAncestorsHeader($container->make('flarum.config'), $policies);
        });

        $this->container->bind('flarum.forum.error_handler', function (Container $container): HandleErrors {
            $inDebugMode = $container['flarum.config']->inDebugMode();

            return new HandleErrors(
                $container->make(Registry::class),
                new ContentNegotiationFormatter(
                    new JsonApiFormatter($inDebugMode),
                    $inDebugMode ? $container->make(WhoopsFormatter::class) : $container->make(ViewFormatter::class),
                ),
                $container->tagged(Reporter::class)
            );
        });

        $this->container->bind('flarum.forum.route_resolver', function (Container $container): ResolveRoute {
            return new ResolveRoute($container->make('flarum.forum.routes'));
        });

        $this->container->bind('flarum.forum.check_for_maintenance', function (Container $container): CheckForMaintenanceMode {
            return new CheckForMaintenanceMode(
                $container->make(MaintenanceMode::class),
                $container->make('flarum.forum.maintenance_route_exclusions')
            );
        });

        $this->container->singleton('flarum.forum.maintenance_route_exclusions', function (): array {
            return ['login', 'maintenance.login'];
        });

        $this->container->singleton('flarum.forum.handler', function (Container $container): MiddlewarePipe {
            $pipe = new MiddlewarePipe;

            foreach ($container->make('flarum.forum.middleware') as $middleware) {
                $pipe->pipe($container->make($middleware));
            }

            $pipe->pipe(new HttpMiddleware\ExecuteRoute());

            return $pipe;
        });

        $this->container->bind('flarum.assets.forum', function (Container $container) {
            /** @var Assets $assets */
            $assets = $container->make('flarum.assets.factory')('forum');

            $assets->js(function (SourceCollector $sources) use ($container): void {
                $sources->addFile(__DIR__.'/../../js/dist/forum.js');
                $sources->addString(function () use ($container) {
                    return $container->make(Formatter::class)->getJs();
                });
            });

            $assets->jsDirectory(function (SourceCollector $sources): void {
                $sources->addDirectory(__DIR__.'/../../js/dist/forum', 'core');
            });

            $assets->css(function (SourceCollector $sources) use ($container): void {
                $sources->addFile(__DIR__.'/../../less/forum.less');
                $sources->addString(function () use ($container) {
                    return $container->make(SettingsRepositoryInterface::class)->get('custom_less', '');
                }, 'custom_less');
            });

            $container->make(AddTranslations::class)->forFrontend('forum')->to($assets);
            $container->make(AddLocaleAssets::class)->to($assets);

            return $assets;
        });

        $this->container->afterResolving(AssetManager::class, function (AssetManager $assets): void {
            $assets->register('forum', 'flarum.assets.forum');
        });

        $this->container->bind('flarum.frontend.forum', function (Container $container, array $parameters = []) {
            /** @var Frontend $frontend */
            $frontend = $container->make('flarum.frontend.factory')('forum');
            $frontend->content($container->make(Content\HomeScreenApp::class), 165);

            if (isset($parameters['content'])) {
                $frontend->content(is_callable($parameters['content']) ? $parameters['content'] : $container->make($parameters['content']), 100);
            }

            return $frontend;
        });

        $this->container->singleton('flarum.forum.discussions.sortmap', function (): array {
            return [
                'latest' => '-lastPostedAt',
                'top' => '-commentCount',
                'newest' => '-createdAt',
                'oldest' => 'createdAt'
            ];
        });

        // How an uploaded logo is stored. The header shows it at most 30px
        // tall, so storing it at 90px keeps it sharp on 3x screens.
        $this->container->singleton('flarum.forum.manifest', function (): array {
            return [];
        });

        $this->container->singleton('flarum.theme.images', function (): array {
            return [];
        });

        $this->container->singleton('flarum.theme.phone_header_logo', function (): array {
            return [];
        });

        $this->container->singleton('flarum.theme.open_as_app', function (): array {
            return [];
        });

        $this->container->singleton('flarum.forum.service_worker', function (): array {
            return [];
        });

        $this->container->singleton('flarum.forum.logo', function (): array {
            return [
                'height' => 90,
                'quality' => 90,
            ];
        });
    }

    public function boot(Container $container, Dispatcher $events, Factory $view): void
    {
        $this->loadViewsFrom(__DIR__.'/../../views', 'flarum.forum');

        $view->share([
            'translator' => $container->make(TranslatorInterface::class),
            'settings' => $container->make(SettingsRepositoryInterface::class),
            'formatter' => $container->make(Formatter::class),
        ]);

        // The standalone pages (errors, password reset, email confirmation...)
        // load none of the forum's assets, so the layout they share is given
        // what it needs to follow the forum's language and color scheme and show
        // its favicon.
        $view->composer('flarum.forum::layouts.basic', function (View $layout) use ($container): void {
            /** @var SettingsRepositoryInterface $settings */
            $settings = $container->make(SettingsRepositoryInterface::class);
            $colorScheme = $container->make(ColorSchemes::class)->default();
            $secondaryColor = $settings->get('theme_secondary_color') ?? '#536F90';
            $darkBodyBg = DarkBodyBackground::cssColor($secondaryColor);
            $locales = $container->make(LocaleManager::class);
            $layout->with([
                'language' => $locales->getLocale(),
                'direction' => $locales->getDirection(),
                'colorScheme' => $colorScheme,
                'darkBodyBg' => $darkBodyBg,
                ...BasicLayoutColors::forPrimaryColor(
                    $settings->get('theme_primary_color') ?? '#000',
                    $secondaryColor,
                    $darkBodyBg,
                    str_ends_with($colorScheme, '-hc'),
                ),
                'faviconUrl' => $container->make(Branding::class)->faviconUrl(),
                'faviconIcoUrl' => $container->make(Branding::class)->faviconIcoUrl(),
                'faviconSvgUrl' => $container->make(Branding::class)->faviconSvgUrl(),
                'appleTouchIconUrl' => $container->make(Branding::class)->appIconUrls()['apple-touch-icon.png'] ?? null,
            ]);
        });

        $view->composer('flarum.forum::error.not_found', function (View $page) use ($container): void {
            $canSearch = $page->getData()['canSearch'] ?? false;
            $discussionsUrl = $searchUrl = null;

            if ($canSearch) {
                try {
                    $discussionsUrl = $container->make(OpenSearchDescription::class)->searchPage();
                    $searchUrl = $container->make(UrlGenerator::class)->to('forum')->route('opensearch.search');
                } catch (Throwable) {
                    // Recovery links must not prevent the error page from rendering.
                    $canSearch = false;
                    $discussionsUrl = $searchUrl = null;
                }
            }

            $page->with(['canSearch' => $canSearch, 'discussionsUrl' => $discussionsUrl, 'searchUrl' => $searchUrl]);
        });

        $events->listen(
            [Enabled::class, Disabled::class, ClearingCache::class],
            function () use ($container): void {
                $recompile = new RecompileFrontendAssets(
                    $container->make('flarum.assets.forum'),
                    $container->make(LocaleManager::class),
                    $container->make('events'),
                    $container->make(SettingsRepositoryInterface::class)
                );
                $recompile->markDirty();
            }
        );

        $events->listen(
            Saved::class,
            function (Saved $event) use ($container): void {
                $validator = new ValidateCustomLess(
                    $container->make('flarum.assets.forum'),
                    $container->make('flarum.locales'),
                    $container,
                    $container->make(SettingsRepositoryInterface::class),
                    $container->make('flarum.less.config'),
                );
                $validator->whenSettingsSaved($event);
            }
        );

        // Redraw after settings validation, before any submitted setting is persisted.
        $this->container->booted(fn () => $events->listen(Saving::class, RedrawAppIcon::class));

        $events->listen(Saved::class, ForgetOutdatedSplashScreens::class);

        $events->listen(
            Saving::class,
            function (Saving $event) use ($container): void {
                $validator = new ValidateCustomLess(
                    $container->make('flarum.assets.forum'),
                    $container->make('flarum.locales'),
                    $container,
                    $container->make(SettingsRepositoryInterface::class),
                    $container->make('flarum.less.config'),
                );
                $validator->whenSettingsSaving($event);
            }
        );
    }

    protected function populateRoutes(RouteCollection $routes, Container $container): void
    {
        $factory = $container->make(RouteHandlerFactory::class);

        $callback = include __DIR__.'/routes.php';
        $callback($routes, $factory);
    }

    protected function setDefaultRoute(RouteCollection $routes, Container $container): void
    {
        $factory = $container->make(RouteHandlerFactory::class);
        $defaultRoute = $container->make('flarum.settings')->get('default_route');

        $toDefaultController = $routes->getRouteData()[0]['GET'][$defaultRoute]['handler'] ?? $factory->toForum(Content\Index::class);

        $routes->get(
            '/',
            'default',
            $toDefaultController
        );
    }
}
