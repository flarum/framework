<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Realtime\Websocket\Connection;
use Flarum\Realtime\Websocket\Logger\WebsocketLogger;
use Flarum\Realtime\Websocket\Server\WsServer;
use Flarum\Realtime\Websocket\Settings;
use Ratchet\WebSocket\MessageComponentInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

function addRoute(RouteCollection $routes, string $method, string $uri, string $handler)
{
    $action = resolve($handler);

    if (is_subclass_of($handler, MessageComponentInterface::class)) {
        if (WebsocketLogger::isEnabled()) {
            $action = WebsocketLogger::decorate($action);
        }

        $action = new WsServer($action, resolve(Settings::class)->maxMessageSize * 1024);
    }

    $routes->add($uri, new Route($uri, ['_controller' => $action], [], [], null, [], [$method]));
}

return function (RouteCollection $routes): void {
    addRoute($routes, 'get', '/app/{appKey}', Connection\Websocket::class);
    addRoute($routes, 'get', '/apps/{appId}/channels', Connection\FetchChannels::class);
    addRoute($routes, 'post', '/apps/{appId}/events', Connection\TriggerEvent::class);
    addRoute($routes, 'post', '/apps/{appId}/users/{userId}/terminate_connections', Connection\TerminateConnections::class);
    addRoute($routes, 'post', '/apps/{appId}/tokens/{tokenId}/terminate_connections', Connection\TerminateConnections::class);
    addRoute($routes, 'post', '/apps/{appId}/api_keys/{apiKeyId}/terminate_connections', Connection\TerminateConnections::class);
};
