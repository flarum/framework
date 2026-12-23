<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extend;

use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Sets which sites may frame a route, overriding the `headers.frameAncestors`
 * config value for that route unless the config turns the header off. It
 * applies to the HTML document a route serves: screens the forum app then
 * navigates to inside the same frame keep this route's value.
 */
class FrameAncestors implements ExtenderInterface
{
    /**
     * @var array<string, string|false>
     */
    protected array $routes = [];

    /**
     * @param string $frontend The frontend whose routes are set: 'forum' or 'admin'.
     *                         Route names are only unique within one frontend.
     */
    public function __construct(
        protected string $frontend
    ) {
        if (! in_array($frontend, ['forum', 'admin'], true)) {
            throw new InvalidArgumentException("Frame ancestors can only be set for the forum and admin frontends, not '$frontend'.");
        }
    }

    /**
     * @param string|false $sources A CSP frame-ancestors source list, e.g. `'*'`
     *                              or `"'self' https://example.com"`; false sends no header.
     */
    public function route(string $routeName, string|false $sources): self
    {
        if ($sources !== false && (trim($sources) === '' || preg_match('/[\x00-\x1f\x7f]/', $sources))) {
            throw new InvalidArgumentException("Invalid frame-ancestors sources for route '$routeName'.");
        }

        $this->routes[$routeName] = $sources;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend("flarum.$this->frontend.frame_ancestors_routes", function (array $routes): array {
            return array_merge($routes, $this->routes);
        });
    }
}
