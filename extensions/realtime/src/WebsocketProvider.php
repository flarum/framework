<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime;

use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Foundation\Config;
use Flarum\Realtime\Push\Jobs\TerminateConnectionsJob;
use Flarum\Realtime\Push\OriginSocket;
use Flarum\Realtime\Push\RealtimeRegistry;
use Flarum\Realtime\Websocket\Api\ChannelRegistry;
use Flarum\Realtime\Websocket\Api\PresenceChannelAuthorizer;
use Flarum\Realtime\Websocket\Channel\Manager;
use Flarum\Realtime\Websocket\Connection\SeenSignatures;
use Flarum\Realtime\Websocket\IndexTypingPresence;
use Flarum\Realtime\Websocket\PusherClientFactory;
use Flarum\Realtime\Websocket\Settings;
use Flarum\Realtime\Websocket\TypingIdentity;
use GuzzleHttp\Client;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;
use Pusher\Pusher;

class WebsocketProvider extends AbstractServiceProvider
{
    public function register()
    {
        $this->container->singleton(RealtimeRegistry::class);
        $this->container->singleton(OriginSocket::class);
        $this->container->singleton(Manager::class);
        $this->container->singleton(IndexTypingPresence::class);
        $this->container->singleton(PresenceChannelAuthorizer::class);
        $this->container->singleton(ChannelRegistry::class);
        $this->container->singleton(TypingIdentity::class);
        $this->container->singleton(SeenSignatures::class);

        $this->container->singleton(Pusher::class, function (Container $container): Pusher {
            $timeout = $container->make(Settings::class)->phpClientTimeout;

            // Given no client the SDK builds one carrying only a timeout, so a
            // push interrupted in transit fails outright. The server on the other
            // end is ours and restarts on deployment, so brief retries are the
            // difference between a lost push and a failed job.
            // A visitor shouldn't wait out the timeout three times; a queue worker can.
            return $this->pusher($container, $timeout, PusherClientFactory::make($timeout, retryTimeouts: PHP_SAPI === 'cli'));
        });

        // For calls made inside a forum request, which must not wait long on a
        // server that hangs.
        $this->container->singleton(TerminateConnectionsJob::INLINE_CLIENT, function (Container $container): Pusher {
            return $this->pusher($container, 1, new Client(['timeout' => 1]));
        });
    }

    private function pusher(Container $container, int $timeout, Client $client): Pusher
    {
        /** @var Settings $settings */
        $settings = $container->make(Settings::class);
        /** @var Config $config */
        $config = $container->make(Config::class);

        $pusher = new Pusher(
            $settings->appKey,
            $settings->appSecret,
            '1',
            [
                'scheme' => $settings->phpClientSecure ? 'https' : 'http',
                'host' => $settings->phpClientHost,
                'port' => $settings->phpClientPort,
                'debug' => $config->inDebugMode(),
                'timeout' => $timeout,
            ],
            $client,
        );

        $pusher->setLogger($container->make(LoggerInterface::class));

        return $pusher;
    }
}
