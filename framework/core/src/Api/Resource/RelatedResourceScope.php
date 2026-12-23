<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Resource;

use Closure;
use Flarum\Api\Context;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Tobyz\JsonApiServer\Exception\ResourceNotFoundException;
use Tobyz\JsonApiServer\Resource\Collection;
use Tobyz\JsonApiServer\Resource\Resource;
use Tobyz\JsonApiServer\Schema\Field\Relationship;

/**
 * @internal
 */
final class RelatedResourceScope
{
    /**
     * @param Relation<*, *, *> $relation
     * @param (callable(Relation<*, *, *>, Context): mixed)|null $constraint
     * @param (Closure(Builder<*>, AbstractDatabaseResource<*>): mixed)|null $beforeScope called for each query a resource scopes
     */
    public static function apply(
        Relation $relation,
        Relationship $field,
        Context $context,
        ?callable $constraint = null,
        ?Closure $beforeScope = null,
    ): void {
        $constrain = function () use ($relation, $context, $constraint): void {
            if ($constraint) {
                self::grouped($relation->getQuery(), fn () => $constraint($relation, $context));
            }
        };

        if ($relation instanceof MorphTo) {
            // MorphTo copies its conditions to the query for each type before
            // running that type's callback, so they have to be there by then.
            $constrain();
            self::scopeMorphTo($relation, $field, $context, $beforeScope);
        } else {
            self::scopeQuery($relation->getQuery(), $field, $context, $beforeScope);
            $constrain();
        }
    }

    /**
     * @return array<string, AbstractDatabaseResource<*>> keyed by type
     */
    public static function resources(Relationship $field, Context $context): array
    {
        $resources = [];

        foreach (self::collections($field, $context) as $collection) {
            foreach ($collection->resources() as $type) {
                try {
                    $resource = $context->api->getResource($type);
                } catch (ResourceNotFoundException) {
                    continue;
                }

                if ($resource instanceof AbstractDatabaseResource) {
                    $resources[$resource->type()] = $resource;
                }
            }
        }

        return $resources;
    }

    private static function scopeMorphTo(MorphTo $relation, Relationship $field, Context $context, ?Closure $beforeScope): void
    {
        // constrain() replaces the callback for a class, which would drop the
        // constraints the relation already has.
        $existing = (fn () => $this->morphableConstraints)->call($relation);

        $constraints = [];

        foreach (array_keys($relation->getDictionary()) as $type) {
            $class = get_class($relation->createModelByType($type));

            $constraints[$class] = function (Builder $query) use ($existing, $class, $field, $context, $beforeScope): void {
                if ($constraint = $existing[$class] ?? null) {
                    self::grouped($query, fn () => $constraint($query));
                }

                self::scopeQuery($query, $field, $context, $beforeScope);
            };
        }

        $relation->constrain($constraints);
    }

    private static function scopeQuery(Builder $query, Relationship $field, Context $context, ?Closure $beforeScope): void
    {
        if (! self::resources($field, $context)) {
            return;
        }

        $resource = self::resourceFor($query->getModel(), $field, $context);

        if (! $resource) {
            // The serializer can't represent these models.
            $query->whereKey([]);
        } elseif ($resource instanceof AbstractDatabaseResource) {
            if ($beforeScope) {
                $beforeScope($query, $resource);
            }

            self::grouped($query, fn () => $resource->scope($query, $context));
        }
    }

    /**
     * The resource the serializer will represent a relation's models with,
     * given an empty one.
     */
    public static function resourceFor(Model $model, Relationship $field, Context $context): ?Resource
    {
        foreach (self::collections($field, $context) as $collection) {
            if ($type = $collection->resource($model, $context)) {
                return $context->api->getResource($type);
            }
        }

        // The records may be represented where the empty model isn't: by the
        // class they load as (a Post loads as the class of its type), or by
        // their attributes.
        foreach (self::resources($field, $context) as $resource) {
            if (is_a($resource->model(), $model::class, true) || is_a($model, $resource->model())) {
                return $resource;
            }
        }

        return null;
    }

    /**
     * @return Collection[]
     */
    private static function collections(Relationship $field, Context $context): array
    {
        $collections = [];

        // NotificationResource lists null for a subject without a resource.
        foreach (array_filter($field->collections) as $name) {
            try {
                $collections[] = $context->api->getCollection($name);
            } catch (ResourceNotFoundException) {
                // Not registered, so nothing can be represented by it.
            }
        }

        return $collections;
    }

    /**
     * Groups the conditions a callback adds apart from those already there, as
     * Eloquent does for local scopes.
     */
    private static function grouped(Builder $query, Closure $callback): void
    {
        $base = $query->getQuery();
        $existing = $base->wheres;

        // A local scope called in the callback regroups every condition the
        // query has by then, so it must only see the callback's own.
        $base->wheres = [];
        $callback();

        $base->wheres = [...self::group($base, $existing), ...self::group($base, $base->wheres)];
    }

    /**
     * Nests conditions that contain an OR. Others stay as they are: MorphTo
     * only moves top-level ones to the table of each type.
     */
    private static function group(QueryBuilder $base, array $wheres): array
    {
        foreach ($wheres as $where) {
            if (str_contains($where['boolean'], 'or') || strtolower($where['type']) === 'raw') {
                $nested = $base->forNestedWhere();
                $nested->wheres = $wheres;

                return [['type' => 'Nested', 'query' => $nested, 'boolean' => 'and']];
            }
        }

        return $wheres;
    }
}
