<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Middleware;

use Flarum\Api\Endpoint\Create;
use Flarum\Api\Endpoint\Update;
use Flarum\Api\Exception\PrecognitionNotSupportedException;
use Flarum\Api\JsonApi;
use Flarum\Api\Precognition;
use Flarum\Api\Resource\AbstractResource;
use Illuminate\Contracts\Container\Container;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface as Handler;

class HandlePrecognitiveRequests implements Middleware
{
    public function __construct(
        protected Container $container
    ) {
    }

    public function process(Request $request, Handler $handler): Response
    {
        if (! Precognition::requested($request)) {
            return $handler->handle($request);
        }

        if (Precognition::wellFormed($request) && $this->supportsPrecognition($request)) {
            $request = $request->withAttribute(Precognition::ATTRIBUTE, true);
        } else {
            // Running the request normally would write what the client only meant to validate.
            $handler = new class implements Handler {
                public function handle(Request $request): Response
                {
                    throw new PrecognitionNotSupportedException();
                }
            };
        }

        // Render errors here so error responses carry the precognition headers too.
        $response = $this->container->make('flarum.api.error_handler')->process($request, $handler);

        return $response
            ->withHeader(Precognition::HEADER, 'true')
            ->withAddedHeader('Vary', Precognition::HEADER);
    }

    protected function supportsPrecognition(Request $request): bool
    {
        $routeName = $request->getAttribute('routeName');

        if (! is_string($routeName)) {
            return false;
        }

        // Endpoint names may contain dots, so the route name can't be split into type and endpoint.
        foreach ($this->container->make(JsonApi::class)->resources as $resource) {
            if (! $resource instanceof AbstractResource) {
                continue;
            }

            $resourceName = implode('.', array_filter([$resource->routeNamePrefix(), $resource->type()]));

            if (! str_starts_with($routeName, "$resourceName.")) {
                continue;
            }

            foreach ($resource->resolveEndpoints() as $endpoint) {
                if ("$resourceName.$endpoint->name" === $routeName) {
                    return $endpoint instanceof Create || $endpoint instanceof Update;
                }
            }
        }

        return false;
    }
}
