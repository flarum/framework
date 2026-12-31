<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Forum\Branding;

use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Container\Container;

/**
 * The forum's web app manifest, which Android and Chrome read for the name and
 * icons of a shortcut added to the home screen. It opens the forum as an app,
 * in a window of its own with a splash screen, unless an admin or an extension
 * turns that off, and then in the browser.
 */
class WebManifest
{
    protected OpenAsApp $openAsApp;

    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected Branding $branding,
        protected UrlGenerator $url,
        protected Container $container,
        protected ShortName $shortName,
        protected SplashScreen $splashScreen,
        ?OpenAsApp $openAsApp = null
    ) {
        $this->openAsApp = $openAsApp ?? resolve(OpenAsApp::class);
    }

    /**
     * Whether pages link the manifest: once there is an app icon for it to
     * list, or an extension has changed it.
     */
    public function isLinked(): bool
    {
        return $this->branding->appIconUrls() !== [] || $this->container->make('flarum.forum.manifest') !== [];
    }

    public function opensAsApp(): bool
    {
        return $this->openAsApp->enabled();
    }

    public function build(): array
    {
        $base = $this->url->to('forum')->base().'/';
        $startPage = $this->startPage();

        $manifest = array_filter([
            // Browsers tell installed apps apart by their id, which is the
            // start URL when there is none: pin it to the forum's address, so
            // a start page doesn't turn existing installs into another app.
            'id' => $startPage === '' ? null : $base,
            'name' => $this->settings->get('forum_title'),
            'short_name' => $this->shortName->setting(),
            'description' => $this->settings->get('forum_description'),
            'start_url' => $base.$startPage,
            'scope' => $base,
            'display' => $this->opensAsApp() ? 'standalone' : 'browser',
            'theme_color' => $this->settings->get('theme_primary_color'),
            'background_color' => $this->splashScreen->background(),
            'icons' => $this->icons(),
        ], fn ($value): bool => $value !== null && $value !== '' && $value !== []);

        foreach ($this->container->make('flarum.forum.manifest') as $modifier) {
            $manifest = $modifier($manifest);
        }

        return $manifest;
    }

    /**
     * Whether the path is a page the app can open to: a forum route that
     * takes no parameters, as for the home page setting.
     */
    public function isStartPage(string $path): bool
    {
        return isset($this->container->make('flarum.forum.routes')->getRouteData()[0]['GET'][$path]);
    }

    /**
     * The page the app opens to, as a path after the forum's address. A page
     * whose extension was disabled falls back to the forum's address.
     */
    protected function startPage(): string
    {
        $path = (string) $this->settings->get('app_start_page');

        return $path !== '' && $this->isStartPage($path) ? ltrim($path, '/') : '';
    }

    /**
     * @return list<array<string, string>>
     */
    protected function icons(): array
    {
        $urls = $this->branding->appIconUrls();
        $icons = [];

        foreach (['icon-192.png' => ['192x192'], 'icon-512.png' => ['512x512'], 'icon-maskable-512.png' => ['512x512', 'maskable']] as $name => $details) {
            if (isset($urls[$name])) {
                $icons[] = ['src' => $urls[$name], 'sizes' => $details[0], 'type' => 'image/png'] + (isset($details[1]) ? ['purpose' => $details[1]] : []);
            }
        }

        return $icons;
    }
}
