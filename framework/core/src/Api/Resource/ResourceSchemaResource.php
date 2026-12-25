<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Resource;

use Flarum\Api\Context;
use Flarum\Api\Describe\ResourceDescriber;
use Flarum\Api\Endpoint;
use Flarum\Api\Schema;
use Flarum\Http\RequestUtil;
use Flarum\User\Exception\PermissionDeniedException;
use Illuminate\Contracts\Container\Container;
use stdClass;
use Tobyz\JsonApiServer\Context as BaseContext;
use Tobyz\JsonApiServer\Exception\ResourceNotFoundException;

/**
 * Describes a resource opted in through `Extend\ApiResource::describable()` to registered
 * actors who can list or create it, as `GET /api/resource-schemas/{type}`.
 *
 * @extends AbstractResource<stdClass>
 */
class ResourceSchemaResource extends AbstractResource implements Contracts\Findable
{
    public function __construct(
        protected Container $container
    ) {
    }

    /**
     * Resolved lazily: `ResourceDescriber` depends on `JsonApi`, which builds this resource.
     */
    protected function describer(): ResourceDescriber
    {
        return $this->container->make(ResourceDescriber::class);
    }

    public function type(): string
    {
        return 'resource-schemas';
    }

    /**
     * @param stdClass $model
     */
    public function getId(object $model, BaseContext $context): string
    {
        return $model->type;
    }

    public function find(string $id, BaseContext $context): ?object
    {
        // `find()` runs before the endpoint's `authenticated()` check, so guests could otherwise probe which types exist.
        RequestUtil::getActor($context->request)->assertRegistered();

        try {
            $resource = $context->api->getResource($id);
        } catch (ResourceNotFoundException) {
            return null;
        }

        // `getResource()` also accepts a class name.
        if ($resource->type() !== $id || ! $this->describer()->isDescribable($resource)) {
            return null;
        }

        $schema = new stdClass();
        $schema->type = $id;
        $schema->resource = $resource;
        $schema->descriptor = null;

        return $schema;
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Show::make()
                ->authenticated()
                ->before(function (Context $context) {
                    if (! $this->describer()->canDescribe($context->model->resource, $context->getActor(), $context->request)) {
                        throw new PermissionDeniedException();
                    }
                }),
        ];
    }

    public function fields(): array
    {
        return array_map(
            fn (string $key) => Schema\Attribute::make($key)
                ->visible(fn (stdClass $schema, Context $context) => array_key_exists($key, $this->descriptor($schema, $context)))
                ->get(fn (stdClass $schema, Context $context) => $this->descriptor($schema, $context)[$key]),
            ResourceDescriber::KEYS
        );
    }

    protected function descriptor(stdClass $schema, Context $context): array
    {
        return $schema->descriptor ??= $this->describer()->describe($schema->resource, $context->getActor(), $context->request);
    }
}
