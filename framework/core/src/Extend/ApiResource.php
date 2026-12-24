<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Extend;

use Flarum\Api\Endpoint\Endpoint;
use Flarum\Extension\Extension;
use Flarum\Foundation\ContainerUtil;
use Illuminate\Contracts\Container\Container;
use ReflectionClass;
use RuntimeException;
use Tobyz\JsonApiServer\Resource\Resource;
use Tobyz\JsonApiServer\Schema\Field\Field;
use Tobyz\JsonApiServer\Schema\Sort;

class ApiResource implements ExtenderInterface
{
    private array $endpoints = [];
    private array $endpointsBefore = [];
    private array $endpointsAfter = [];
    private array $removeEndpoints = [];
    private array $endpoint = [];
    private array $fields = [];
    private array $fieldsBefore = [];
    private array $fieldsAfter = [];
    private array $removeFields = [];
    private array $field = [];
    private array $sorts = [];
    private array $removeSorts = [];
    private array $sort = [];
    private bool $describable = false;
    private array $rowAbilities = [];

    public function __construct(
        /**
         * Must be a class-string of a class that extends \Flarum\Api\Resource\AbstractResource or \Flarum\Api\Resource\AbstractDatabaseResource.
         *
         * @var class-string<\Flarum\Api\Resource\AbstractResource>
         */
        private readonly string $resourceClass
    ) {
    }

    /**
     * Add endpoints to the resource.
     *
     * @param callable|class-string $endpoints must be a callable that returns an array of objects that implement \Flarum\Api\Endpoint\Endpoint.
     */
    public function endpoints(callable|string $endpoints): self
    {
        $this->endpoints[] = $endpoints;

        return $this;
    }

    /**
     * Add endpoints to the resource before a certain endpoint.
     *
     * @param string $before the name of the endpoint to add the new endpoints before.
     * @param callable|class-string $endpoints must be a callable that returns an array of objects that implement \Flarum\Api\Endpoint\Endpoint.
     */
    public function endpointsBefore(string $before, callable|string $endpoints): self
    {
        $this->endpointsBefore[] = [$before, $endpoints];

        return $this;
    }

    /**
     * Add endpoints to the resource after a certain endpoint.
     *
     * @param string $after the name of the endpoint to add the new endpoints after.
     * @param callable|class-string $endpoints must be a callable that returns an array of objects that implement \Flarum\Api\Endpoint\Endpoint.
     */
    public function endpointsAfter(string $after, callable|string $endpoints): self
    {
        $this->endpointsAfter[] = [$after, $endpoints];

        return $this;
    }

    /**
     * Add endpoints to the resource before all other endpoints.
     *
     * @param callable|class-string $endpoints must be a callable that returns an array of objects that implement \Flarum\Api\Endpoint\Endpoint.
     */
    public function endpointsBeforeAll(callable|string $endpoints): self
    {
        $this->endpointsBefore[] = [0, $endpoints];

        return $this;
    }

    /**
     * Remove endpoints from the resource.
     *
     * @param array $endpoints must be an array of names of the endpoints.
     * @param callable|class-string|null $condition a callable that returns a boolean or a string that represents whether this should be applied.
     */
    public function removeEndpoints(array $endpoints, callable|string|null $condition = null): self
    {
        $this->removeEndpoints[] = [$endpoints, $condition];

        return $this;
    }

    /**
     * Modify an endpoint.
     *
     * @param string|string[] $endpointNameOrClass the name or class name of the endpoint or an array of so.
     * @param callable|class-string $mutator a callable that accepts an endpoint and returns the modified endpoint.
     */
    public function endpoint(string|array $endpointNameOrClass, callable|string $mutator): self
    {
        foreach ((array) $endpointNameOrClass as $item) {
            $this->endpoint[$item][] = $mutator;
        }

        return $this;
    }

    /**
     * Add fields to the resource.
     *
     * @param callable|class-string $fields must be a callable that returns an array of objects that implement \Tobyz\JsonApiServer\Schema\Field.
     */
    public function fields(callable|string $fields): self
    {
        $this->fields[] = $fields;

        return $this;
    }

    /**
     * Add fields to the resource before a certain field.
     *
     * @param string $before the name of the field to add the new fields before.
     * @param callable|class-string $fields must be a callable that returns an array of objects that implement \Tobyz\JsonApiServer\Schema\Field.
     */
    public function fieldsBefore(string $before, callable|string $fields): self
    {
        $this->fieldsBefore[] = [$before, $fields];

        return $this;
    }

    /**
     * Add fields to the resource after a certain field.
     *
     * @param string $after the name of the field to add the new fields after.
     * @param callable|class-string $fields must be a callable that returns an array of objects that implement \Tobyz\JsonApiServer\Schema\Field.
     */
    public function fieldsAfter(string $after, callable|string $fields): self
    {
        $this->fieldsAfter[] = [$after, $fields];

        return $this;
    }

    /**
     * Remove fields from the resource.
     *
     * @param array $fields must be an array of field names.
     * @param callable|class-string|null $condition a callable that returns a boolean or a string that represents whether this should be applied.
     */
    public function removeFields(array $fields, callable|string|null $condition = null): self
    {
        $this->removeFields[] = [$fields, $condition];

        return $this;
    }

    /**
     * Modify a field.
     *
     * @param string|string[] $field the name of the field or an array of field names.
     * @param callable|class-string $mutator a callable that accepts a field and returns the modified field.
     */
    public function field(string|array $field, callable|string $mutator): self
    {
        foreach ((array) $field as $fieldItem) {
            $this->field[$fieldItem][] = $mutator;
        }

        return $this;
    }

    /**
     * Add sorts to the resource.
     *
     * @param callable|class-string $sorts must be a callable that returns an array of objects that implement \Tobyz\JsonApiServer\Schema\Sort.
     */
    public function sorts(callable|string $sorts): self
    {
        $this->sorts[] = $sorts;

        return $this;
    }

    /**
     * Remove sorts from the resource.
     *
     * @param array $sorts must be an array of sort names.
     * @param callable|class-string|null $condition a callable that returns a boolean or a string that represents whether this should be applied.
     */
    public function removeSorts(array $sorts, callable|string|null $condition = null): self
    {
        $this->removeSorts[] = [$sorts, $condition];

        return $this;
    }

    /**
     * Modify a sort.
     *
     * @param string|string[] $sort the name of the sort or an array of sort names.
     * @param callable|class-string $mutator a callable that accepts a sort and returns the modified sort.
     */
    public function sort(string|array $sort, callable|string $mutator): self
    {
        foreach ((array) $sort as $sortItem) {
            $this->sort[$sortItem][] = $mutator;
        }

        return $this;
    }

    /**
     * Opt the resource in to the `resource-schemas` descriptor endpoint, which
     * the generic admin resource components read.
     *
     * Any extension can opt in any resource, including one it does not own.
     *
     * A static string, boolean, integer or number default (`->default('x')`) is
     * published to every actor who can write the field on create, and a literal
     * rule (`->rule('max:100')`), except a `not_in` list, to every such actor it
     * applies to. What a closure computes is never published: a closure default is
     * left out, and only the name of a rule that a closure built counts, such as
     * `required` or `numeric`.
     *
     * The rules of a field with its own `->deserialize()` or a custom type that has one,
     * and of every field of a resource that overrides `mutateDataBeforeValidation()`,
     * are not published: they check a value the client does not have, so the server
     * decides. The same goes for another field's condition on such a field
     * (`required_with:thatField`), and for one that compares the value of a date or an
     * array (`required_if:date,2026-01-01`): the server compares an object or an array
     * there, which the form can't judge.
     *
     * A rule's condition runs against a blank record and an empty request, so one
     * that reads either must return false when `$context instanceof DescribeContext`,
     * or throw when its rule relaxes the others (`sometimes`, `numeric`), which
     * leaves the whole field to the server.
     *
     * Create fills in a missing field's default before validating, so a required
     * field with a non-empty static default is described as optional on create.
     * The server decides when the default is a closure, or when a create condition
     * names a field whose default the form does not start from. If a closure
     * default always yields a value, describe the field as optional on create with
     * `->rule('sometimes', fn (Context $context) => $context->creating())`. Next
     * to a `Rule::when()`, the server still decides: it may make the value nullable.
     *
     * "Can write" is the field's own `writable()`, and only for the modes open
     * to the actor: create when the Create endpoint admits them, update when
     * the Update endpoint does or a row ability (`rowAbilities()`) may.
     */
    public function describable(): self
    {
        $this->describable = true;

        return $this;
    }

    /**
     * Name the attributes that carry each record's permission for the generic
     * admin resource components' row actions, in the resource's descriptor.
     *
     * By default, `edit` is `canEdit` and `delete` is `canDelete`, when the
     * resource has those attributes. Pass a null to remove a row action.
     *
     * ```php
     * (new Extend\ApiResource(UserResource::class))->rowAbilities(['edit' => 'canModerate']);
     * ```
     *
     * @param array<'edit'|'delete', string|null> $abilities
     */
    public function rowAbilities(array $abilities): self
    {
        $this->rowAbilities = array_merge($this->rowAbilities, $abilities);

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        if ($this->rowAbilities) {
            $container->extend('flarum.api.resource_row_abilities', function (array $abilities) {
                $abilities[$this->resourceClass] = array_merge($abilities[$this->resourceClass] ?? [], $this->rowAbilities);

                return $abilities;
            });
        }

        if ($this->describable) {
            $container->extend('flarum.api.describable_resources', function (array $resources) {
                if (! in_array($this->resourceClass, $resources, true)) {
                    $resources[] = $this->resourceClass;
                }

                return $resources;
            });
        }

        if (! (new ReflectionClass($this->resourceClass))->isAbstract()) {
            $container->extend('flarum.api.resources', function (array $resources) {
                if (! in_array($this->resourceClass, $resources, true)) {
                    $resources[] = $this->resourceClass;
                }

                return $resources;
            });
        }

        /** @var class-string<\Flarum\Api\Resource\AbstractResource> $resourceClass */
        $resourceClass = $this->resourceClass;

        $resourceClass::mutateEndpoints(
            /**
             * @var Endpoint[] $endpoints
             */
            function (array $endpoints, Resource $resource) use ($container): array {
                foreach ($this->endpoints as $newEndpointsCallback) {
                    $newEndpointsCallback = ContainerUtil::wrapCallback($newEndpointsCallback, $container);
                    $endpoints = array_merge($endpoints, $newEndpointsCallback());
                }

                foreach ($this->endpointsBefore as [$before, $newEndpointsCallback]) {
                    $newEndpointsCallback = ContainerUtil::wrapCallback($newEndpointsCallback, $container);

                    if ($before === 0) {
                        array_unshift($endpoints, ...$newEndpointsCallback());
                    } else {
                        $newEndpoints = $newEndpointsCallback();
                        $beforeIndex = array_search($before, array_column($endpoints, 'name'));

                        if ($beforeIndex !== false) {
                            array_splice($endpoints, $beforeIndex, 0, $newEndpoints);
                        }
                    }
                }

                foreach ($this->endpointsAfter as [$after, $newEndpointsCallback]) {
                    $newEndpointsCallback = ContainerUtil::wrapCallback($newEndpointsCallback, $container);
                    $newEndpoints = $newEndpointsCallback();
                    $afterIndex = array_search($after, array_column($endpoints, 'name'));

                    if ($afterIndex !== false) {
                        array_splice($endpoints, $afterIndex + 1, 0, $newEndpoints);
                    }
                }

                foreach ($this->removeEndpoints as $removeEndpointClass) {
                    [$endpointsToRemove, $condition] = $removeEndpointClass;

                    if ($this->isApplicable($condition, $resource, $container)) {
                        $endpoints = array_filter($endpoints, fn (Endpoint $endpoint) => ! in_array($endpoint->name, $endpointsToRemove));
                    }
                }

                foreach ($endpoints as $key => $endpoint) {
                    $endpointClass = $endpoint::class;

                    if (! empty($this->endpoint[$endpoint->name]) || ! empty($this->endpoint[$endpointClass])) {
                        foreach (array_merge($this->endpoint[$endpoint->name] ?? [], $this->endpoint[$endpointClass] ?? []) as $mutator) {
                            $mutateEndpoint = ContainerUtil::wrapCallback($mutator, $container);
                            $endpoint = $mutateEndpoint($endpoint, $resource);

                            if (! $endpoint instanceof Endpoint) {
                                throw new RuntimeException('The endpoint mutator must return an instance of '.Endpoint::class);
                            }
                        }
                    }

                    $endpoints[$key] = $endpoint;
                }

                return $endpoints;
            }
        );

        $resourceClass::mutateFields(function (array $fields, Resource $resource) use ($container): array {
            foreach ($this->fields as $newFieldsCallback) {
                $newFieldsCallback = ContainerUtil::wrapCallback($newFieldsCallback, $container);
                $fields = array_merge($fields, $newFieldsCallback());
            }

            foreach ($this->fieldsBefore as [$before, $newFieldsCallback]) {
                $newFieldsCallback = ContainerUtil::wrapCallback($newFieldsCallback, $container);
                $newFields = $newFieldsCallback();
                $beforeIndex = array_search($before, array_column($fields, 'name'));

                if ($beforeIndex !== false) {
                    array_splice($fields, $beforeIndex, 0, $newFields);
                }
            }

            foreach ($this->fieldsAfter as [$after, $newFieldsCallback]) {
                $newFieldsCallback = ContainerUtil::wrapCallback($newFieldsCallback, $container);
                $newFields = $newFieldsCallback();
                $afterIndex = array_search($after, array_column($fields, 'name'));

                if ($afterIndex !== false) {
                    array_splice($fields, $afterIndex + 1, 0, $newFields);
                }
            }

            foreach ($this->removeFields as $field) {
                [$fieldsToRemove, $condition] = $field;

                if ($this->isApplicable($condition, $resource, $container)) {
                    $fields = array_filter($fields, fn (Field $f) => ! in_array($f->name, $fieldsToRemove));
                }
            }

            foreach ($fields as $key => $field) {
                if (! empty($this->field[$field->name])) {
                    foreach ($this->field[$field->name] as $mutator) {
                        $mutateField = ContainerUtil::wrapCallback($mutator, $container);
                        $field = $mutateField($field);

                        if (! $field instanceof Field) {
                            throw new RuntimeException('The field mutator must return an instance of '.Field::class);
                        }
                    }
                }

                $fields[$key] = $field;
            }

            return $fields;
        });

        $resourceClass::mutateSorts(function (array $sorts, Resource $resource) use ($container): array {
            foreach ($this->sorts as $newSortsCallback) {
                $newSortsCallback = ContainerUtil::wrapCallback($newSortsCallback, $container);
                $sorts = array_merge($sorts, $newSortsCallback());
            }

            foreach ($this->removeSorts as $sort) {
                [$sortsToRemove, $condition] = $sort;

                if ($this->isApplicable($condition, $resource, $container)) {
                    $sorts = array_filter($sorts, fn (Sort $s) => ! in_array($s->name, $sortsToRemove));
                }
            }

            foreach ($sorts as $key => $sort) {
                if (! empty($this->sort[$sort->name])) {
                    foreach ($this->sort[$sort->name] as $mutator) {
                        $mutateSort = ContainerUtil::wrapCallback($mutator, $container);
                        $sort = $mutateSort($sort);

                        if (! $sort instanceof Sort) {
                            throw new RuntimeException('The sort mutator must return an instance of '.Sort::class);
                        }
                    }
                }

                $sorts[$key] = $sort;
            }

            return $sorts;
        });
    }

    private function isApplicable(callable|string|null $callback, Resource $resource, Container $container): bool
    {
        if (! isset($callback)) {
            return true;
        }

        $callback = ContainerUtil::wrapCallback($callback, $container);

        return (bool) $callback($resource);
    }
}
