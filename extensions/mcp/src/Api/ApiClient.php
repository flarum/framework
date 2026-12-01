<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mcp\Api;

use Flarum\Api\ClientMiddlewarePipe;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Api\JsonApi;
use Flarum\Api\Middleware\ThrottleApi;
use Flarum\Api\Resource\AbstractResource;
use Flarum\Foundation\ReadOnlyMode;
use Flarum\Http\RequestUtil;
use Flarum\Mcp\Capability\McpContext;
use Flarum\Mcp\Exception\ErrorResponse;
use Flarum\Mcp\Exception\ToolError;
use Flarum\User\User;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Laminas\Diactoros\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tobyz\JsonApiServer\Exception\NotFoundException;
use Tobyz\JsonApiServer\Exception\ResourceNotFoundException;

/**
 * Calls the forum's JSON:API as the MCP actor.
 *
 * Every call is a real request through `JsonApi::handle()`, so the endpoint's
 * `authenticated()` / `can()` / `admin()` gates, the model lookup and its
 * visibility scope, validation and events all run exactly as they do over
 * HTTP. `process()` is never used: it skips the gates and the lookup. The `api`
 * middleware runs around it, as extensions set per-request state there (e.g.
 * whose votes or read state the response reports). Every `flarum.api.throttlers`
 * entry runs before the endpoint, and throttling is never bypassed.
 *
 * It is also where the `mcp:write` scope is enforced: whatever a tool declares
 * about itself, no write reaches the forum without it.
 */
class ApiClient
{
    /**
     * The JSON:API query parameters; any other all-lowercase name is refused.
     */
    public const array QUERY_KEYS = ['filter', 'sort', 'page', 'include', 'fields'];

    protected ?ClientMiddlewarePipe $middleware = null;

    /**
     * @param list<string> $scopes the MCP scopes of the request
     */
    public function __construct(
        protected JsonApi $api,
        protected Container $container,
        protected User $actor,
        protected array $scopes,
        protected ?ServerRequestInterface $parent = null,
    ) {
    }

    /**
     * Run a command bus command that changes the forum, for the rare write
     * that has no JSON:API endpoint. The same write rule applies.
     *
     * @param bool $ownState whether it only changes the actor's own state, such
     *                       as read markers, which read-only mode still allows
     */
    public function dispatch(object $command, bool $ownState = false): mixed
    {
        $this->assertCanWrite();

        // A command skips the API middleware that enforces read-only mode on every other write.
        if (! $ownState && $this->container->make(ReadOnlyMode::class)->appliesTo($this->actor)) {
            throw new ToolError($this->container->make(TranslatorInterface::class)->trans('flarum-mcp.api.read_only'));
        }

        return $this->container->make(Dispatcher::class)->dispatch($command);
    }

    /**
     * @throws ToolError unless the request may change the forum
     */
    public function assertCanWrite(): void
    {
        if ($this->actor->isGuest()) {
            throw new ToolError($this->container->make(TranslatorInterface::class)->trans('flarum-mcp.api.requires_sign_in'));
        }

        if (! in_array(McpContext::SCOPE_WRITE, $this->scopes, true)) {
            throw new ToolError($this->container->make(TranslatorInterface::class)->trans('flarum-mcp.api.requires_write_scope'));
        }
    }

    /**
     * @param array<string, mixed> $query filter, sort, page, include, fields
     */
    public function index(string $type, array $query = []): ApiResult
    {
        return $this->call($type, 'index', null, $query);
    }

    /**
     * @param array<string, mixed> $query
     */
    public function show(string $type, string $id, array $query = []): ApiResult
    {
        return $this->call($type, 'show', $id, $query);
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships JSON:API relationship objects, e.g. `['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]]`
     * @param array<string, mixed> $query
     */
    public function create(string $type, array $attributes, array $relationships = [], array $query = []): ApiResult
    {
        return $this->call($type, 'create', null, $query, $this->document($type, null, $attributes, $relationships));
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     * @param array<string, mixed> $query
     */
    public function update(string $type, string $id, array $attributes, array $relationships = [], array $query = []): ApiResult
    {
        return $this->call($type, 'update', $id, $query, $this->document($type, $id, $attributes, $relationships));
    }

    public function delete(string $type, string $id): void
    {
        $this->call($type, 'delete', $id);
    }

    /**
     * Call a custom endpoint of a resource.
     *
     * @param string $path the path below the type, e.g. `/12/close`
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    public function endpoint(string $type, string $endpoint, string $method, string $path, array $query = [], ?array $body = null): ApiResult
    {
        $resource = $this->resource($type);
        $definition = $this->findEndpoint($resource, $endpoint);

        return $this->send($resource, $definition, $method, '/'.$type.'/'.ltrim($path, '/'), $query, $body);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    protected function call(string $type, string $endpointName, ?string $id, array $query = [], ?array $body = null): ApiResult
    {
        $resource = $this->resource($type);
        $endpoint = $this->findEndpoint($resource, $endpointName);

        $path = '/'.$type.str_replace('{id}', rawurlencode((string) $id), $endpoint->path);

        return $this->send($resource, $endpoint, $endpoint->method, $path, $query, $body);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    protected function send(AbstractResource $resource, Endpoint $endpoint, string $method, string $path, array $query, ?array $body): ApiResult
    {
        // The same rule JsonApi::validateQueryParameters() applies over HTTP:
        // all-lowercase names are reserved by JSON:API, and only these five
        // exist; a name with any other character is implementation-specific.
        $reserved = array_filter(
            array_keys($query),
            fn ($key) => ! preg_match('/[^a-z]/', (string) $key) && ! in_array($key, static::QUERY_KEYS, true)
        );

        if ($reserved) {
            throw new InvalidArgumentException('Unsupported JSON:API query parameter(s): '.implode(', ', $reserved));
        }

        if (strtoupper($method) !== 'GET') {
            $this->assertCanWrite();
        }

        $routeName = $resource->type().'.'.$endpoint->name;

        if ($prefix = $resource->routeNamePrefix()) {
            $routeName = "$prefix.$routeName";
        }

        $routeParameters = $this->routeParameters($endpoint->path, substr($path, strlen('/'.$resource->type())));

        $request = (new ServerRequest([], [], rtrim($path, '/') ?: '/', strtoupper($method)))
            ->withHeader('Accept', JsonApi::MEDIA_TYPE)
            ->withQueryParams($query)
            ->withAttribute('routeName', $routeName)
            ->withAttribute('routeParameters', $routeParameters)
            ->withAttribute('bypassCsrfToken', true)
            ->withAttribute('ipAddress', $this->parent?->getAttribute('ipAddress'));

        if ($body !== null) {
            $request = $request
                ->withHeader('Content-Type', JsonApi::MEDIA_TYPE)
                ->withParsedBody($body);
        }

        $request = RequestUtil::withActor($request, $this->actor);

        if ($this->parent) {
            $request = RequestUtil::withPostSource($request, RequestUtil::getPostSource($this->parent));
        }

        $response = $this->middleware()->process($request, new CallEndpoint($this->api, $resource::class, $endpoint->name));

        // Middleware may answer instead of throwing: errors go through the same
        // rules as exceptions, and a server error's details stay on the server.
        $status = $response->getStatusCode();

        if ($status >= 500) {
            throw new RuntimeException("API middleware answered HTTP $status");
        } elseif ($status === 404) {
            throw new NotFoundException();
        } elseif ($status >= 300) {
            throw new ErrorResponse($status, $this->decode($response)['errors'] ?? []);
        }

        return new ApiResult($this->decode($response), $query);
    }

    /**
     * As core's API client runs it, less route resolution (the endpoint is
     * already chosen) and error handling (the tools report errors), and with
     * throttling even where the API client skips it.
     */
    protected function middleware(): ClientMiddlewarePipe
    {
        if (! $this->middleware) {
            $exclude = [
                ...array_diff($this->container->make('flarum.api_client.exclude_middleware'), [ThrottleApi::class]),
                'flarum.api.route_resolver',
            ];

            $this->middleware = (new ClientMiddlewarePipe(
                $this->container,
                array_values(array_filter(
                    $this->container->make('flarum.api.middleware'),
                    fn ($middleware) => ! in_array($middleware, $exclude, true)
                ))
            ))->errorHandling(false);
        }

        return $this->middleware;
    }

    /**
     * @return array<string, string>
     */
    protected function routeParameters(string $pattern, string $path): array
    {
        $patternSegments = explode('/', trim($pattern, '/'));
        $pathSegments = explode('/', trim($path, '/'));
        $parameters = [];

        foreach ($patternSegments as $index => $segment) {
            if (preg_match('/^\{(\w+)(?::[^}]*)?\}$/', $segment, $match) && isset($pathSegments[$index])) {
                $parameters[$match[1]] = rawurldecode($pathSegments[$index]);
            }
        }

        return $parameters;
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(?ResponseInterface $response): array
    {
        if (! $response) {
            return [];
        }

        $body = (string) $response->getBody();

        if ($body === '') {
            return [];
        }

        $decoded = json_decode($body, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     * @return array<string, mixed>
     */
    protected function document(string $type, ?string $id, array $attributes, array $relationships): array
    {
        $data = ['type' => $type];

        if ($id !== null) {
            $data['id'] = $id;
        }

        if ($attributes) {
            $data['attributes'] = $attributes;
        }

        if ($relationships) {
            $data['relationships'] = $relationships;
        }

        return ['data' => $data];
    }

    protected function resource(string $type): AbstractResource
    {
        try {
            $resource = $this->api->getResource($type);
        } catch (ResourceNotFoundException) {
            $resource = null;
        }

        if (! $resource instanceof AbstractResource) {
            throw new ToolError("Unknown resource type \"$type\".");
        }

        return $resource;
    }

    protected function findEndpoint(AbstractResource $resource, string $name): Endpoint
    {
        foreach ($resource->resolveEndpoints() as $endpoint) {
            if ($endpoint instanceof Endpoint && $endpoint->name === $name) {
                return $endpoint;
            }
        }

        throw new ToolError("The \"{$resource->type()}\" resource has no \"$name\" endpoint.");
    }
}
