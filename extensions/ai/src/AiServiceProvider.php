<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Ai;

use Flarum\Ai\Features\FeatureRegistry;
use Flarum\Ai\Unconfigured\UnconfiguredProvider;
use Flarum\Ai\Usage\Attribution;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Laravel\Ai\AiManager as BaseAiManager;
use Laravel\Ai\AiServiceProvider as LaravelAiServiceProvider;

/**
 * The Laravel AI SDK's own provider, without its config file, which would take
 * providers' keys and URLs from the server's environment, and without the
 * publishing and make:* commands, which need laravel/framework and which it
 * registers whenever it runs in a console, including queue workers.
 *
 * Its conversation store isn't bound. Its tables need a Flarum migration,
 * which comes with conversation support.
 *
 * @internal
 */
class AiServiceProvider extends LaravelAiServiceProvider
{
    public function register(): void
    {
        // laravel/ai calls through facades (Ai, Http, Event), which Flarum never
        // roots. They're also cleared, so none hands back an instance from an
        // earlier app: tests boot one per test.
        Facade::setFacadeApplication($this->app->make(Application::class));
        Facade::clearResolvedInstances();

        // One of each per request: the registry is filled by extenders, the
        // attribution is shared between a feature call and the listeners that
        // meter it, and the keys hold changes between a save's two events.
        $this->app->singleton(FeatureRegistry::class);
        $this->app->singleton(Attribution::class);
        $this->app->singleton(ConnectionKeys::class);

        // Bound under laravel/ai's own name, so its facades and helpers use it too.
        $this->app->singleton(BaseAiManager::class, fn (Application $app) => (new AiManager($app))->extend(
            AiConfig::UNCONFIGURED,
            fn (Application $app, array $config): UnconfiguredProvider => new UnconfiguredProvider($config, $app->make(Dispatcher::class))
        ));

        // The same manager under its own name, for what needs its additions.
        $this->app->alias(BaseAiManager::class, AiManager::class);
    }

    public function boot(): void
    {
        parent::boot();

        // Configured at boot rather than when the manager is resolved: agents
        // read `ai.default` straight from config to choose their provider,
        // before they ever touch the manager.
        $this->app->make(ConfigureAi::class)();
    }

    protected function registerCommands(): void
    {
    }

    protected function registerPublishing(): void
    {
    }
}
