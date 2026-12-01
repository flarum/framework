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

/**
 * A route let through here must change nothing but what logging in or out
 * does, or the actor's own state such as a read marker.
 */
class ReadOnlyMode implements ExtenderInterface
{
    /** @var array<string, array<string, array<callable|class-string|null>>> */
    protected array $routes = [];

    /** @var string[] */
    protected array $attributes = [];

    /** @var class-string[] */
    protected array $scheduledCommands = [];

    /**
     * Let a named route through. With several conditions for one route, from
     * core or other extensions, any one of them lets a request through.
     *
     * @param string $frontend `forum`, `api` or `admin`
     * @param (callable(\Psr\Http\Message\ServerRequestInterface, \Flarum\User\User): bool)|class-string|null $when
     *        let it through only when this returns true
     */
    public function allowRoute(string $frontend, string $routeName, callable|string|null $when = null): self
    {
        $this->routes[$frontend][$routeName][] = $when;

        return $this;
    }

    /**
     * Let a JSON:API update through when it changes nothing but these attributes.
     *
     * @param string[] $attributes
     */
    public function allowUpdate(string $routeName, array $attributes): self
    {
        return $this->allowRoute('api', $routeName, \Flarum\Foundation\ReadOnlyMode::onlyAttributes($attributes));
    }

    /**
     * Keep a `can…` attribute that is about reading, which read-only mode would
     * otherwise serialize as false. `canView…`, `canSearch…`, `canSee…` and
     * `canUse…` are kept already.
     */
    public function keepAttribute(string $name): self
    {
        $this->attributes[] = $name;

        return $this;
    }

    /**
     * Keep running a command scheduled with `Extend\Console::schedule()`. Read-only
     * mode pauses scheduled tasks, as they mostly write.
     *
     * @param class-string $command
     */
    public function runScheduledCommand(string $command): self
    {
        $this->scheduledCommands[] = $command;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend('flarum.http.read_only.routes', function (array $routes) {
            foreach ($this->routes as $frontend => $names) {
                foreach ($names as $name => $conditions) {
                    $routes[$frontend][$name] = array_merge($routes[$frontend][$name] ?? [], $conditions);
                }
            }

            return $routes;
        });

        $container->extend('flarum.http.read_only.attributes', function (array $attributes) {
            return array_merge($attributes, $this->attributes);
        });

        $container->extend('flarum.console.scheduled.read_only', function (array $commands) {
            return array_merge($commands, $this->scheduledCommands);
        });
    }
}
