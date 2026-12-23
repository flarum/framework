<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Console;

use Flarum\Frontend\Compiler\AssetsRevision;
use Flarum\Group\PermissionCache;
use Flarum\Realtime\Websocket\Channel\Manager;
use Flarum\Realtime\Websocket\IndexTypingPresence;
use Flarum\Realtime\Websocket\Logger\ConnectionLogger;
use Flarum\Realtime\Websocket\Logger\HttpLogger;
use Flarum\Realtime\Websocket\Logger\WebsocketLogger;
use Flarum\Realtime\Websocket\RevokedTokenSweep;
use Flarum\Realtime\Websocket\Server\HttpServer;
use Flarum\Realtime\Websocket\Server\IoServer;
use Flarum\Realtime\Websocket\Settings;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;
use Ratchet\Http\Router;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Socket\SocketServer;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

class ServeCommand extends Command
{
    protected $signature = 'realtime:serve
        {--ignore-extension-toggles : Ignore killing the daemon when extensions are en- or disabled}
        {--debug : Allow debugging of all connections}';
    protected $description = 'Starts the realtime websocket server using the configured settings. (daemonize this)';

    public function handle(Settings $settings, Repository $cache): void
    {
        $this->loggers();

        $loop = Loop::get();

        $this->registerTimers($loop, $cache);

        $this->getLaravel()->instance(LoopInterface::class, $loop);

        // Catch everything, including notices when we run the php serve command
        // with --debug.
        set_error_handler(
            [$this, 'errorHandler'],
            $this->option('debug') ? E_ALL : E_ALL & ~E_NOTICE & ~E_STRICT & ~E_DEPRECATED
        );

        $socket = new SocketServer(uri: $listensOn = "{$settings->serverHost}:{$settings->serverPort}", loop: $loop);

        $routes = tap(new RouteCollection, function ($router): void {
            $routes = include __DIR__.'/../../../resources/routes/websocket.php';

            $routes($router);
        });

        $app = new Router(
            new UrlMatcher($routes, new RequestContext)
        );

        $maxRequestSize = \getenv('WSS_MAX_REQUEST_SIZE_KB') ?: 256;

        $http = new HttpServer(
            $app,
            $maxRequestSize * 1024
        );

        if (HttpLogger::isEnabled()) {
            $http = HttpLogger::decorate($http);
        }

        $io = new IoServer($http, $socket, $loop);

        $this->info("Starting websocket server, which listens on $listensOn.");
        $this->info("App key expected is $settings->appKey");
        $this->info("Max connections $settings->maxConnections");

        $io->run();
    }

    protected function registerTimers(LoopInterface $loop, Repository $cache): void
    {
        $this->restartOnCachedSignal($loop, $cache);
        $this->restartOnExtensionChanges($loop);
        $this->sweepIndexTyping($loop);
        $this->pruneTerminations($loop);
        $this->sweepRevokedTokens($loop);
        $this->refreshPermissionCache($loop);
        $this->broadcastAssetsRevisionOnStartup($loop);
    }

    protected function loggers(): void
    {
        $debug = $this->option('debug');

        $this->getLaravel()->singleton(HttpLogger::class, function () use ($debug) {
            return (new HttpLogger($this->output))
                ->enable($debug)
                ->verbose($this->output->isVerbose());
        });

        $this->getLaravel()->singleton(WebsocketLogger::class, function () use ($debug) {
            return (new WebsocketLogger($this->output))
                ->enable($debug)
                ->verbose($this->output->isVerbose());
        });

        $this->getLaravel()->bind(ConnectionLogger::class, function () use ($debug) {
            return (new ConnectionLogger($this->output))
                ->enable($debug)
                ->verbose($this->output->isVerbose());
        });
    }

    public function errorHandler(int $errno, string $errstr, string $errfile, int $errline): bool
    {
        // Don't throw exceptions for deprecation notices, warnings, or notices in debug mode
        // Just log them to output instead
        if (in_array($errno, [E_DEPRECATED, E_USER_DEPRECATED, E_NOTICE, E_USER_NOTICE])) {
            if ($this->option('debug')) {
                $this->warn("[$errno] $errstr in $errfile:$errline");
            }

            return true;
        }

        // Throw exceptions for actual errors
        throw new \Exception("$errno, $errstr, $errfile:$errline");
    }

    /**
     * Expire stale index-typing presence and emit falling-edge "stopped typing"
     * signals, so list dots clear without each client running its own per-discussion
     * timer. Swept faster than the TTL (6s) to keep the clear-lag small.
     */
    protected function sweepIndexTyping(LoopInterface $loop): void
    {
        $presence = $this->getLaravel()->make(IndexTypingPresence::class);

        $loop->addPeriodicTimer(2, function () use ($presence): void {
            $presence->sweep();
        });
    }

    protected function sweepRevokedTokens(LoopInterface $loop): void
    {
        $sweep = $this->getLaravel()->make(RevokedTokenSweep::class);

        $run = function (callable $check): void {
            try {
                $check();
            } catch (\Throwable $e) {
                // A database hiccup must not stop the server; the next run retries.
                $this->getLaravel()->make(LoggerInterface::class)->warning('Revoked token sweep failed: '.$e->getMessage());
            }
        };

        $loop->addPeriodicTimer(30, fn () => $run($sweep));
        $loop->addPeriodicTimer(2, fn () => $run($sweep->checkNew(...)));
    }

    protected function pruneTerminations(LoopInterface $loop): void
    {
        $manager = $this->getLaravel()->make(Manager::class);

        $loop->addPeriodicTimer(60, fn () => $manager->pruneTerminations());
    }

    /**
     * The daemon restarts on every deployment, so a fresh start signals that the
     * served assets may have changed. After a short delay (to let clients dropped
     * by the restart reconnect), broadcast the current asset revision to every
     * connected channel so browsing users are prompted to reload. Clients that
     * reconnect later still pick the change up via the API response header.
     */
    protected function broadcastAssetsRevisionOnStartup(LoopInterface $loop): void
    {
        $loop->addTimer(20, function (): void {
            $manager = $this->getLaravel()->make(Manager::class);
            $token = $this->getLaravel()->make(AssetsRevision::class)->token();

            $payload = (object) [
                'event' => 'assetsRevision',
                'data' => ['revision' => $token],
            ];

            $manager->getChannels()->then(function (array $channels) use ($payload): void {
                foreach ($channels as $name => $channel) {
                    if ($name === 'public' || str_starts_with($name, 'private-user=')) {
                        $payload->channel = $name;
                        $channel->broadcast($payload);
                    }
                }
            });
        });
    }

    /**
     * Permission changes made by other processes never reach the daemon's copy
     * of core's permission cache.
     */
    protected function refreshPermissionCache(LoopInterface $loop): void
    {
        $permissions = $this->getLaravel()->make(PermissionCache::class);

        $loop->addPeriodicTimer(10, fn () => $permissions->flush());
    }

    protected function restartOnCachedSignal(LoopInterface $loop, Repository $cache): void
    {
        $loop->addPeriodicTimer(10, function (TimerInterface $timer) use ($loop, $cache): void {
            if ($cache->has($key = HaltCommand::KEY)) {
                $this->warn('Halt signal received, killing to restart.');

                $cache->forget($key);

                $loop->stop();
            }
        });
    }

    protected function restartOnExtensionChanges(LoopInterface $loop): void
    {
        $enabled = null;

        $loop->addPeriodicTimer(10, function (TimerInterface $timer) use ($loop, &$enabled): void {
            $app = $this->getLaravel();

            // If a Redis-backed settings cache is bound (e.g. fof/redis), use the settings
            // repository which will read from Redis. Otherwise fall back to a direct DB query,
            // because the default MemoryCacheSettingsRepository is a per-process in-memory cache
            // that never reflects external changes in a long-running process.
            if ($app->bound('cache.settings')) {
                $newState = $app->make(SettingsRepositoryInterface::class)->get('extensions_enabled');
            } else {
                /** @var ConnectionInterface $connection */
                $connection = $app->make(ConnectionInterface::class);
                $newState = $connection->table('settings')
                    ->where('key', 'extensions_enabled')
                    ->value('value');
            }

            if ($enabled === null || $newState === $enabled) {
                $enabled = $newState;

                return;
            }

            if ($this->option('ignore-extension-toggles')) {
                $enabled = $newState;

                $this->warn('One or more extensions have changed, but ignoring due to flag --ignore-extension-toggles.');

                return;
            }

            $this->warn('One or more extensions have changed, killing to restart.');

            $loop->stop();
        });
    }
}
