<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Http;

use Flarum\Api\JsonApi;
use Illuminate\Contracts\Container\Container;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * @internal
 */
class ApiResourceHandler
{
    /**
     * @param class-string<\Tobyz\JsonApiServer\Resource\AbstractResource> $resourceClass
     */
    public function __construct(
        protected Container $container,
        public readonly string $resourceClass,
        public readonly string $endpointName
    ) {
    }

    public function __invoke(Request $request, array $routeParams): Response
    {
        /** @var JsonApi $api */
        $api = $this->container->make(JsonApi::class);

        // Internal requests (e.g. a frontend page preloading its API
        // document via Api\Client) forward the browser's query string,
        // which may carry params like `fbclid` that the JSON:API spec
        // requires us to reject on external requests. Skip that strict
        // validation internally so such params don't 400 the page; the
        // resource still only acts on the params it understands.
        if (! RequestUtil::isInternal($request)) {
            $api->validateQueryParameters($request);
        }

        $request = $request->withQueryParams(array_merge($request->getQueryParams(), $routeParams));

        return $api->forResource($this->resourceClass)
            ->forEndpoint($this->endpointName)
            ->handle($request);
    }
}
