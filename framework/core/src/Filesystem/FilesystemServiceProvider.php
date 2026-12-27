<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Filesystem;

use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Foundation\IconImage\IconImageUploader;
use Flarum\Foundation\Paths;
use Flarum\Http\UrlGenerator;
use Illuminate\Contracts\Container\Container;
use Illuminate\Filesystem\Filesystem;
use League\Flysystem\Visibility;

class FilesystemServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton('files', function (): Filesystem {
            return new Filesystem();
        });

        $this->container->singleton('flarum.filesystem.disks', function (): array {
            return [
                'flarum-assets' => function (Paths $paths, UrlGenerator $url): array {
                    return [
                        'root' => "$paths->public/assets",
                        'url' => $url->to('forum')->path('assets'),
                        'visibility' => Visibility::PUBLIC
                    ];
                },
                'flarum-avatars' => function (Paths $paths, UrlGenerator $url): array {
                    return [
                        'root' => "$paths->public/assets/avatars",
                        'url' => $url->to('forum')->path('assets/avatars')
                    ];
                },
                'flarum-icons' => function (Paths $paths, UrlGenerator $url): array {
                    return [
                        'root' => "$paths->public/assets/icons",
                        'url' => $url->to('forum')->path('assets/icons'),
                        // The disk creates its directory on the first upload,
                        // which would otherwise be private (0700): unreadable
                        // by a web server running as another user.
                        'visibility' => Visibility::PUBLIC
                    ];
                },
            ];
        });

        $this->container->singleton('flarum.filesystem.drivers', function (): array {
            return [];
        });

        $this->container->singleton('flarum.filesystem.resolved_drivers', function (Container $container): array {
            return array_map(function ($driverClass) use ($container) {
                return $container->make($driverClass);
            }, $container->make('flarum.filesystem.drivers'));
        });

        $this->container->singleton('filesystem', function (Container $container): FilesystemManager {
            return new FilesystemManager(
                $container,
                $container->make('flarum.filesystem.disks'),
                $container->make('flarum.filesystem.resolved_drivers')
            );
        });

        // Every icon image URL a serialized group or tag carries goes through it.
        $this->container->singleton(IconImageUploader::class);
    }
}
