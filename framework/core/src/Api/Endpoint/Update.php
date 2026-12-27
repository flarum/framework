<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Endpoint;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Concerns\HandlesPrecognition;
use Flarum\Api\Endpoint\Concerns\HasAuthorization;
use Flarum\Api\Endpoint\Concerns\HasCustomHooks;
use Flarum\Api\Endpoint\Concerns\IncludesData;
use Flarum\Api\Endpoint\Concerns\SavesAndValidatesData;
use Flarum\Api\Endpoint\Concerns\ShowsResources;
use Flarum\Api\Resource\AbstractResource;
use Flarum\Database\Eloquent\Collection;
use RuntimeException;
use Tobyz\JsonApiServer\Resource\Updatable;

class Update extends Endpoint
{
    use SavesAndValidatesData;
    use ShowsResources;
    use IncludesData;
    use HasAuthorization;
    use HasCustomHooks;
    use HandlesPrecognition;

    public static function make(?string $name = null): static
    {
        return parent::make($name ?? 'update');
    }

    public function setUp(): void
    {
        $this->route('PATCH', '/{id}')
            ->action(function (Context $context): object {
                $model = $context->model;

                [$context, $data] = $this->parseAndValidate($context);

                $this->setValues($context, $data);

                /** @var AbstractResource $resource */
                $resource = $context->resource;

                $context = $context->withModel($model = $resource->updateAction($model, $context));

                $this->saveFields($context, $data);

                return $this->callAfterHook($context, $model);
            })
            ->beforeSerialization(function (Context $context, object $model) {
                $this->loadRelations(Collection::make([$model]), $context, $this->getInclude($context));
            });
    }

    protected function validatePrecognitive(Context $context): void
    {
        $this->parseAndValidate($context);
    }

    /**
     * The part of the action that a precognitive request runs as well.
     *
     * @return array{Context, array<string, mixed>} the context to save with, and the deserialized data
     */
    protected function parseAndValidate(Context $context): array
    {
        /** @var AbstractResource $resource */
        $resource = $context->resource($context->collection->resource($context->model, $context));

        $context = $context->withResource($resource);

        if (! $resource instanceof Updatable) {
            throw new RuntimeException(
                sprintf('%s must implement %s', get_class($resource), Updatable::class),
            );
        }

        $this->callBeforeHook($context);

        $data = $this->parseData($context);

        $this->assertFieldsValid($context, $data);
        $this->deserializeValues($context, $data);
        $this->assertDataValid($context, $data);

        return [$context, $data];
    }
}
