<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Frontend;

use Flarum\Extension\Event\Disabled;
use Flarum\Extension\Event\Enabled;
use Flarum\Extension\ExtensionManager;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Foundation\Config;
use Flarum\Foundation\Event\ClearingCache;
use Flarum\Foundation\FontAwesome;
use Flarum\Foundation\Paths;
use Flarum\Frontend\Compiler\DatabaseVersioner;
use Flarum\Frontend\Compiler\FileVersioner;
use Flarum\Frontend\Compiler\Source\SourceCollector;
use Flarum\Frontend\Compiler\VersionerInterface;
use Flarum\Frontend\Driver\BasicTitleDriver;
use Flarum\Frontend\Driver\TitleDriverInterface;
use Flarum\Frontend\ExternalAssets\ExternalAssetManager;
use Flarum\Http\RequestUtil;
use Flarum\Http\SlugManager;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\LocaleManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\ConnectionInterface;
use Psr\Http\Message\ServerRequestInterface;

class FrontendServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        // Revisions live in their own table, a row per asset, rather than in a
        // single JSON value beside the compiled files. Every instance rebuilds
        // a dirty asset set on its next request, and pruning stale chunks
        // writes during ordinary renders, so revisions are recorded
        // concurrently — and saving the whole map back on each write silently
        // drops whatever was recorded in the meantime. {@see FileVersioner}
        // remains for anyone who needs the manifest file itself.
        $this->container->singleton(VersionerInterface::class, function (Container $container) {
            return new DatabaseVersioner(
                $container->make(ConnectionInterface::class)
            );
        });

        $this->container->singleton('flarum.assets', function (Container $container) {
            return new AssetManager($container, $container->make(LocaleManager::class));
        });

        $this->container->singleton(ExternalAssetManager::class, function (Container $container) {
            return new ExternalAssetManager(
                $container->make(Config::class),
                $container->make(SettingsRepositoryInterface::class)
            );
        });

        $this->container->singleton('flarum.assets.factory', function (Container $container) {
            return function (string $name) use ($container) {
                $paths = $container[Paths::class];

                $assets = new Assets(
                    $name,
                    $container->make('filesystem')->disk('flarum-assets'),
                    $paths->storage,
                    null,
                    $container->make('flarum.frontend.custom_less_functions')
                );

                // Always include FontAwesome LESS import paths
                // Even when using CDN/Kit, we need the base CSS classes compiled into the bundle
                // The CDN/Kit will override font-face declarations but class definitions remain the same
                $assets->setLessImportDirs([
                    $paths->vendor.'/flarum/font-awesome/css' => ''
                ]);

                $assets->css($this->addBaseCss(...));
                $assets->localeCss($this->addBaseCss(...));

                return $assets;
            };
        });

        $this->container->singleton('flarum.frontend.factory', function (Container $container) {
            return function (string $name) use ($container) {
                /** @var Frontend $frontend */
                $frontend = $container->make(Frontend::class);

                $frontend->content(function (Document $document) use ($name) {
                    $document->layoutView = 'flarum::frontend.'.$name;
                }, 200);

                $frontend->content($container->make(Content\Assets::class)->forFrontend($name), 190);
                $frontend->content($container->make(Content\CorePayload::class), 180);
                $frontend->content(function (Document $document) use ($container, $name) {
                    $payload = $container->make(ExternalAssetManager::class)->toFrontendPayload($name);

                    if ($payload !== null) {
                        $document->payload['externalAssets'] = $payload;
                    }
                }, 175);
                $frontend->content($container->make(Content\Meta::class), 170);

                $frontend->content(function (Document $document) use ($container) {
                    $default_preloads = $container->make('flarum.frontend.default_preloads');

                    // The forum/admin stylesheet blocks paint (parser-discovered <link
                    // rel="stylesheet">), so the next thing on the critical path is forum.js
                    // booting the SPA. Preload JS at high priority so it lands while CSS is
                    // still being fetched, rather than waiting for the body parser to discover
                    // the <script> tag.
                    $js_preloads = [];

                    foreach ($document->js as $url) {
                        $js_preloads[] = [
                            'href' => $url,
                            'as' => 'script',
                            'fetchpriority' => 'high',
                        ];
                    }

                    $document->preloads = array_merge(
                        $js_preloads,
                        $default_preloads,
                        $document->preloads,
                    );

                    // Add FontAwesome CDN or Kit if configured
                    /** @var FontAwesome $fontAwesome */
                    $fontAwesome = $container->make(FontAwesome::class);

                    if (! $fontAwesome->needsBundledFonts()) {
                        // When the icons come from a Kit or CDN, the compiled CSS binds
                        // their font name to a blank placeholder until the remote
                        // stylesheet arrives (see less/common/Iconography.less). If it
                        // never arrives — an adblocker eating the kit, a dead CDN — the
                        // icons would stay blank, so this rescue rebinds the name to the
                        // bundled Free fonts: visible glyphs, even if not the ones the
                        // forum paid for. Wired to `onerror` on the tags below, and to a
                        // watchdog in the frontend for failures that produce no error
                        // event, like a kit script that loads but whose stylesheet
                        // request is blocked. Declared before them so it exists whenever
                        // they fire.
                        $faces = '';
                        foreach (['fa-regular-400' => 400, 'fa-solid-900' => 900] as $file => $weight) {
                            $faces .= '@font-face{font-family:"Font Awesome 7 Free";font-style:normal;font-weight:'.$weight.';font-display:block;'
                                .'src:url("'.self::bundledFontUrl($container, $file.'.woff2').'") format("woff2")}';
                        }

                        $document->head['fontawesome-rescue'] = '<script>window.flarumRescueIconFonts=function(){var f=window.flarumRescueIconFonts;if(f.done)return;f.done=true;'
                            .'var s=document.createElement("style");s.textContent='.json_encode($faces).';document.head.appendChild(s)};</script>';
                    }

                    $rescue = ' onerror="window.flarumRescueIconFonts&&window.flarumRescueIconFonts()"';

                    if ($fontAwesome->useCdn()) {
                        $cdnUrl = $fontAwesome->cdnUrl();
                        if (! empty($cdnUrl)) {
                            $cdnParts = parse_url($cdnUrl);
                            if (! empty($cdnParts['host'])) {
                                $cdnOrigin = e($cdnParts['scheme'].'://'.$cdnParts['host']);
                                $document->head['fontawesome-cdn-preconnect'] = '<link rel="preconnect" href="'.$cdnOrigin.'" crossorigin>';
                                $document->head['fontawesome-cdn-dns-prefetch'] = '<link rel="dns-prefetch" href="'.$cdnOrigin.'">';
                            }
                            // Load asynchronously — FA icons are only rendered after JS boots the
                            // SPA, so there is no FOUC risk from deferring this stylesheet.
                            //
                            // Deliberately without a <noscript> counterpart: the icons are
                            // rendered by the SPA, so a browser with scripting off has no icon
                            // elements on the page for this stylesheet to style. The fallback
                            // only ever bought such a browser an extra request.
                            $document->head['fontawesome-cdn'] = '<link rel="preload" href="'.e($cdnUrl).'" as="style" crossorigin="anonymous" onload="this.onload=null;this.rel=\'stylesheet\'"'.$rescue.'>';
                        }
                    } elseif ($fontAwesome->useKit()) {
                        $kitUrl = $fontAwesome->kitUrl();
                        if (! empty($kitUrl)) {
                            $kitParts = parse_url($kitUrl);
                            if (! empty($kitParts['host'])) {
                                $kitOrigin = e($kitParts['scheme'].'://'.$kitParts['host']);
                                $document->head['fontawesome-kit-preconnect'] = '<link rel="preconnect" href="'.$kitOrigin.'" crossorigin>';
                                $document->head['fontawesome-kit-dns-prefetch'] = '<link rel="dns-prefetch" href="'.$kitOrigin.'">';
                            }
                            // Defer Kit JS — it has no dependencies and nothing depends on it
                            // executing synchronously; defer keeps it out of the critical path
                            // while preserving execution order relative to other deferred scripts.
                            $document->head['fontawesome-kit'] = '<script src="'.e($kitUrl).'" crossorigin="anonymous" defer'.$rescue.'></script>';
                        }
                    }

                    /** @var SettingsRepositoryInterface $settings */
                    $settings = $container->make(SettingsRepositoryInterface::class);

                    $colorSchemes = $container->make(ColorSchemes::class);

                    // Add document classes/attributes for design use cases.
                    $document->extraAttributes['data-theme'] = function (ServerRequestInterface $request) use ($colorSchemes) {
                        return $colorSchemes->for(RequestUtil::getActor($request));
                    };

                    // Inline script that settles data-theme on <html> before first paint so that
                    // the critical CSS block can apply the correct background colour without a
                    // flash. Goes into $preHead so it executes before the main stylesheet link
                    // is processed. It starts from the data-theme above, so a user's own scheme
                    // holds from the first paint rather than once the app has booted.
                    $document->preHead['color-scheme'] = '<script>(function(){'
                        .file_get_contents(__DIR__.'/../../js/preboot/colorScheme.js')
                        .'applyColorScheme('.implode(',', array_map(
                            // The schemes are free text from the settings, inside a <script>.
                            fn (mixed $argument) => json_encode($argument, JSON_HEX_TAG),
                            [$colorSchemes->default(), $colorSchemes->usersCanChoose(), $colorSchemes->disabled()]
                        )).')})()</script>';

                    // Build critical CSS with the theme-accurate dark body background.
                    // Formula mirrors the LESS: hsl(@secondary-hue, min(20%, @secondary-sat), 10%).
                    $secondaryHex = $settings->get('theme_secondary_color') ?? '#536F90';
                    $darkBg = DarkBodyBackground::cssColor($secondaryHex);
                    $document->criticalCss = 'body{margin:0;background:#fff}'
                        .'[data-theme^=dark] body{background:'.$darkBg.'}'
                        .'#flarum-loading{text-align:center;padding:50px 0;font-size:18px;color:#aaa}';
                    $document->extraAttributes['data-colored-header'] = $settings->get('theme_colored_header') ? 'true' : 'false';
                    $document->extraAttributes['class'][] = function (ServerRequestInterface $request) {
                        return RequestUtil::getActorHtmlClass($request);
                    };
                }, 160);

                return $frontend;
            };
        });

        $this->container->singleton(
            'flarum.frontend.default_preloads',
            function (Container $container) {
                /** @var FontAwesome $fontAwesome */
                $fontAwesome = $container->make(FontAwesome::class);

                $preloads = [];

                // Only preload the bundled fonts when the icons are drawn from them.
                // That includes a CDN or Kit source with no URL, which falls back
                // to the bundled fonts.
                if ($fontAwesome->needsBundledFonts()) {
                    // Versioned like the stylesheet's own font URLs. A preload
                    // only helps when its URL is exactly the one the CSS asks
                    // for; with a bare URL here and `?v=` in the CSS, every page
                    // downloaded both fonts twice.
                    $preloads = [
                        [
                            'href' => self::bundledFontUrl($container, 'fa-solid-900.woff2'),
                            'as' => 'font',
                            'type' => 'font/woff2',
                            'crossorigin' => ''
                        ], [
                            'href' => self::bundledFontUrl($container, 'fa-regular-400.woff2'),
                            'as' => 'font',
                            'type' => 'font/woff2',
                            'crossorigin' => ''
                        ]
                    ];
                }

                return $preloads;
            }
        );

        $this->container->singleton(
            'flarum.frontend.custom_less_functions',
            function (Container $container) {
                $extensionsEnabled = $container->make(ExtensionManager::class)->getEnabled();

                // Please note that these functions do not go through the same transformation which the Theme extender's
                // `addCustomLessFunction` method does. You'll need to use the correct Less tree return type, and get
                // parameter values with `$arg->value`.
                return [
                    'is-extension-enabled' => function (\Less_Tree_Quoted $extensionId) use ($extensionsEnabled) {
                        return new \Less_Tree_Quoted('', in_array($extensionId->value, $extensionsEnabled) ? 'true' : 'false');
                    }
                ];
            }
        );

        $this->container->singleton(TitleDriverInterface::class, function (Container $container) {
            return $container->make(BasicTitleDriver::class);
        });

        $this->container->alias(TitleDriverInterface::class, 'flarum.frontend.title_driver');

        $this->container->singleton('flarum.less.config', function (Container $container) {
            return [
                'config-primary-color' => [
                    'key' => 'theme_primary_color',
                ],
                'config-secondary-color' => [
                    'key' => 'theme_secondary_color',
                ],
            ];
        });

        $this->container->singleton(
            'flarum.less.custom_variables',
            function (Container $container) {
                return [
                    // Whether the compiled CSS binds the icon font name to the
                    // bundled Free files, or to a blank placeholder that a Kit or
                    // CDN replaces when its stylesheet lands. See
                    // less/common/Iconography.less for the whole story.
                    'fa-bundled-fonts' => function () use ($container) {
                        return $container->make(FontAwesome::class)->needsBundledFonts() ? 'true' : 'false';
                    },
                ];
            }
        );

        $this->container->bind('flarum.assets.common', function (Container $container) {
            /** @var \Flarum\Frontend\Assets $assets */
            $assets = $container->make('flarum.assets.factory')('common');

            $assets->jsDirectory(function (SourceCollector $sources) {
                $sources->addDirectory(__DIR__.'/../../js/dist/common', 'core');
            });

            return $assets;
        });

        $this->container->afterResolving(AssetManager::class, function (AssetManager $assets) {
            $assets->register('common', 'flarum.assets.common');
        });
    }

    public function boot(Container $container, Dispatcher $events, ViewFactory $views): void
    {
        $this->loadViewsFrom(__DIR__.'/../../views', 'flarum');

        $views->share([
            'translator' => $container->make('translator'),
            'url' => $container->make(UrlGenerator::class),
            'slugManager' => $container->make(SlugManager::class)
        ]);

        $events->listen(
            [Enabled::class, Disabled::class, ClearingCache::class],
            function () use ($container) {
                $recompile = new RecompileFrontendAssets(
                    $container->make('flarum.assets.common'),
                    $container->make(LocaleManager::class),
                    $container->make('events'),
                    $container->make(SettingsRepositoryInterface::class)
                );
                $recompile->markDirty();
            }
        );
    }

    public function addBaseCss(SourceCollector $sources): void
    {
        $sources->addFile(__DIR__.'/../../less/common/variables.less');
        $sources->addFile(__DIR__.'/../../less/common/mixins.less');

        $this->addLessVariables($sources);
    }

    /**
     * The dark-mode body background colour for a secondary colour hex, as
     * hsl(@secondary-hue, min(20%, @secondary-sat), 10%).
     *
     * @deprecated Use {@see DarkBodyBackground::cssColor()} instead.
     */
    public static function computeDarkBodyBg(string $hex): string
    {
        return DarkBodyBackground::cssColor($hex);
    }

    private function addLessVariables(SourceCollector $sources): void
    {
        $sources->addString(function () {
            $vars = $this->container->make('flarum.less.config');
            $extDefinedVars = $this->container->make('flarum.less.custom_variables');

            $settings = $this->container->make(SettingsRepositoryInterface::class);

            $customLess = array_reduce(array_keys($vars), function ($string, $name) use ($vars, $settings) {
                $var = $vars[$name];
                $value = $settings->get($var['key'], $var['default'] ?? null);

                if (isset($var['callback'])) {
                    $value = $var['callback']($value);
                }

                return $string."@$name: {$value};";
            }, '');

            foreach ($extDefinedVars as $name => $value) {
                $customLess .= "@$name: {$value()};";
            }

            return $customLess;
        });
    }

    /**
     * The URL of a bundled Font Awesome webfont, stamped with the same revision
     * the compiled stylesheet gives it.
     *
     * LessCompiler::finalize() appends `?v=<hash of the font file>` to every
     * font URL in the CSS, so a changed font is a new URL. Anything else that
     * points at the same font has to carry that revision too, or the browser
     * treats it as a different file. The revision comes from the assets, which
     * read the same file the stylesheet's revision comes from.
     */
    protected static function bundledFontUrl(Container $container, string $file): string
    {
        $url = $container->make('filesystem')->disk('flarum-assets')->url('fonts/'.$file);

        $revision = $container->make('flarum.assets.forum')->fontRevision($file);

        if ($revision === null) {
            return $url;
        }

        // As LessCompiler::finalize() does: don't add a second `?` to a URL that
        // already has a query string.
        return $url.(str_contains($url, '?') ? '&' : '?').'v='.$revision;
    }
}
