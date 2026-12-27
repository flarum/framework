<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Middleware;

use Flarum\Api\Exception\PrecognitionNotSupportedException;
use Flarum\Api\JsonApi;
use Flarum\Api\Precognition;
use Flarum\Api\Resource\AbstractResource;
use Flarum\Http\ApiResourceHandler;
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
            // Ignoring the header would save what the client only meant to validate.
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
        // The route's name may belong to a controller that replaced the endpoint.
        $handler = $request->getAttribute('routeHandler');

        if (! $handler instanceof ApiResourceHandler) {
            return false;
        }

        /** @var AbstractResource $resource */
        $resource = $this->container->make(JsonApi::class)->getCollection($handler->resourceClass);

        foreach ($resource->resolveEndpoints() as $endpoint) {
            if ($endpoint->name === $handler->endpointName) {
                return $endpoint->isPrecognitive();
            }
        }

        return false;
    }
}
