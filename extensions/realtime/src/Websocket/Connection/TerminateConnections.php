<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Websocket\Connection;

use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;

class TerminateConnections extends Controller
{
    protected bool $rejectsReplays = true;

    public function __invoke(ServerRequestInterface $request): mixed
    {
        // Read from the signed path: the router also puts the id in the query,
        // where an unsigned parameter of the same name would win.
        if (! preg_match('~/(users|tokens|api_keys)/([1-9]\d*)/terminate_connections$~', $request->getUri()->getPath(), $m)) {
            return new JsonResponse(['error' => 'Invalid id.'], 400);
        }

        match ($m[1]) {
            'users' => $this->manager->terminateUserConnections((int) $m[2]),
            'tokens' => $this->manager->terminateCredentialConnections(["token:$m[2]"]),
            'api_keys' => $this->manager->terminateCredentialConnections(["apiKey:$m[2]"]),
        };

        return new JsonResponse(new stdClass());
    }
}
