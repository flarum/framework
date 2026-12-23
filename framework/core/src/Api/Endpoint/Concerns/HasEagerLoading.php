<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Endpoint\Concerns;

use Closure;
use Flarum\Api\Context as FlarumContext;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Resource\RelatedResourceScope;
use Flarum\Api\Schema\Relationship\ToMany;
use Flarum\Api\Schema\Relationship\ToOne;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use Tobyz\JsonApiServer\Context;

/**
 * This is directed at eager loading relationships apart from the request includes.
 */
trait HasEagerLoading
{
    /**
     * @var array<string|Closure>
     */
    protected array $loadRelations = [];

    /**
     * @var array<string, callable>
     */
    protected array $loadRelationWhere = [];

    /**
     * Eager loads relationships needed for serializer logic.
     *
     * @param string|string[]|Closure(string[] $included, Context $context): (string|string[]) $relations
     */
    public function eagerLoad(array|string|Closure $relations): static
    {
        if (! $relations instanceof Closure) {
            $this->loadRelations = array_merge($this->loadRelations, array_map('strval', (array) $relations));
        } else {
            $this->loadRelations[] = $relations;
        }

        return $this;
    }

    /**
     * Eager load relations when a relation is included in the serialized response.
     *
     * @param array<string, array<string>> $includedToRelations An array of included relation to relations to load 'includedRelation' => ['relation1', 'relation2']
     */
    public function eagerLoadWhenIncluded(array $includedToRelations): static
    {
        return $this->eagerLoad(function (array $included) use ($includedToRelations): array {
            $relations = [];

            foreach ($includedToRelations as $includedRelation => $includedRelations) {
                if (in_array($includedRelation, $included)) {
                    $relations = array_merge($relations, $includedRelations);
                }
            }

            return $relations;
        });
    }

    /**
     * Allows loading a relationship with additional query modification.
     *
     * @param string $relation: Relationship name, see load method description.
     * @param callable $callback
     *
     * The callback to modify the query, should accept:
     * - \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Relations\Relation $query: A query object.
     * - Context $context: An instance of the API context.
     * - array $relations: An array of relations that are to be loaded.
     */
    public function eagerLoadWhere(string $relation, callable $callback): static
    {
        $this->loadRelationWhere = array_merge($this->loadRelationWhere, [$relation => $callback]);

        return $this;
    }

    /**
     * Eager loads relationships before serialization.
     */
    protected function loadRelations(Collection $models, Context $context, array $included = []): void
    {
        $resource = $context->collection;

        if (! $resource instanceof AbstractDatabaseResource) {
            return;
        }

        $included = $this->stringInclude($included);

        $relations = $this->compileSimpleEagerLoads($context, $included);
        $addedRelationWhere = $this->compileWhereEagerLoads($context);

        foreach ($addedRelationWhere as $name => $callable) {
            $relations[] = $name;
        }

        if (! empty($relations)) {
            $relations = array_unique($relations);
        }

        $whereRelations = [];
        $simpleRelations = [];

        foreach ($relations as $relation) {
            if (isset($addedRelationWhere[$relation])) {
                $whereRelations[$relation] = $addedRelationWhere[$relation];
            } else {
                $simpleRelations[] = $relation;
            }
        }

        if (! empty($whereRelations)) {
            $models->loadMissing($this->scopeEagerLoads(
                array_keys($whereRelations),
                $context,
                $resource,
                $whereRelations
            ));
        }

        if (! empty($simpleRelations)) {
            $models->loadMissing($this->scopeEagerLoads($simpleRelations, $context, $resource));
        }

        $this->setInverseRelations(
            $models,
            $context,
            $resource,
            array_merge(array_keys($whereRelations), $simpleRelations)
        );
    }

    /**
     * Apply each related resource's scope() to eager-loaded relations.
     *
     * The serialiser uses a relation that is already loaded as it is, so one
     * that is eager loaded without its resource's scope() (i.e. whereVisibleTo)
     * is serialised with no visibility check.
     *
     * Note that Eloquent binds a path's callback to its LAST segment only,
     * so 'firstPost.user.groups' => $scope would scope `groups` and leave
     * `firstPost` unscoped. Each path is expanded into its prefixes, each
     * scoped by the resource that owns it.
     *
     * @param string[] $relations
     * @return array<string, callable>
     */
    private function scopeEagerLoads(array $relations, Context $context, AbstractDatabaseResource $resource, array $callbacks = []): array
    {
        // Resource scopes are declared against Flarum's context. Without one
        // there is nothing to apply, so fall back to what each route would
        // have loaded: its own callbacks where it has them, bare names
        // otherwise.
        if (! $context instanceof FlarumContext) {
            return $callbacks ?: $relations;
        }

        $scoped = [];

        foreach ($relations as $relation) {
            $owners = [$resource];
            $parents = [];
            $path = '';

            foreach (explode('.', $relation) as $segment) {
                $path = $path === '' ? $segment : "$path.$segment";
                $callback = $callbacks[$path] ?? null;
                $fields = $this->relationshipFields($owners, $segment, $context);

                $scoped[$path] = function (Relation $query) use ($fields, $parents, $context, $callback): void {
                    $field = $this->fieldForRelation($query, $fields, $parents, $context);

                    // A relationship marked withoutRelatedScope() is read by
                    // more than the serialiser, so it is loaded in full.
                    if ($field && $field->relatedScope) {
                        RelatedResourceScope::apply($query, $field, $context, $callback);
                    } elseif ($callback) {
                        $callback($query, $context);
                    }
                };

                $owners = array_merge(...array_map(
                    fn (ToOne|ToMany $field): array => RelatedResourceScope::resources($field, $context),
                    array_values($fields)
                ));
                $parents = $fields;
            }
        }

        return $scoped;
    }

    /**
     * The relationship field a relation path segment refers to, if any.
     */
    private function relationshipField(AbstractDatabaseResource $resource, string $segment, Context $context): ToOne|ToMany|null
    {
        $field = collect($context->fields($resource))
            ->first(fn ($field): bool => ($field instanceof ToOne || $field instanceof ToMany)
                && (($field->property ?? $field->name) === $segment || $field->name === $segment));

        return $field instanceof ToOne || $field instanceof ToMany ? $field : null;
    }

    /**
     * @param AbstractDatabaseResource[] $owners
     * @return array<string, ToOne|ToMany> keyed by the type of the resource each belongs to
     */
    private function relationshipFields(array $owners, string $segment, FlarumContext $context): array
    {
        $fields = [];

        foreach ($owners as $owner) {
            if ($field = $this->relationshipField($owner, $segment, $context)) {
                $fields[$owner->type()] = $field;
            }
        }

        return $fields;
    }

    /**
     * @param array<string, ToOne|ToMany> $fields those the relation may be loaded for
     * @param array<string, ToOne|ToMany> $parents those its owner may have been loaded for
     */
    private function fieldForRelation(Relation $relation, array $fields, array $parents, FlarumContext $context): ToOne|ToMany|null
    {
        if (! $parents) {
            return reset($fields) ?: null;
        }

        // The parent of a relation through another model is that model.
        $owner = $relation instanceof HasOneOrManyThrough
            ? (fn () => $this->farParent)->call($relation)
            : $relation->getParent();

        foreach ($parents as $parent) {
            $type = RelatedResourceScope::resourceFor($owner, $parent, $context)?->type();

            if ($type !== null && isset($fields[$type])) {
                return $fields[$type];
            }
        }

        // Our Collection loads a relation of different models as that of the
        // first, which needn't be one that exposes it.
        foreach ($fields as $field) {
            if ($relation instanceof MorphTo || RelatedResourceScope::resourceFor($relation->getRelated(), $field, $context)) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Point relations loaded above back at the models they were loaded for.
     *
     * The relationship buffer does this for the relations it loads (see
     * EloquentBuffer::load()), but relations pre-loaded here arrive through
     * loadMissing(), which wires nothing back — and the buffer then skips
     * them because they are already loaded. Serializing such a related model
     * re-fetched its parent one row at a time: every visibility check on an
     * included firstPost read $post->discussion, which IS the discussion
     * being listed.
     *
     * @param string[] $relations
     */
    private function setInverseRelations(Collection $models, Context $context, AbstractDatabaseResource $resource, array $relations): void
    {
        if ($models->isEmpty() || empty($relations)) {
            return;
        }

        /** @var array<string, ToOne|ToMany> $fields */
        $fields = array_filter(
            $context->fields($resource),
            fn ($field): bool => $field instanceof ToOne || $field instanceof ToMany
        );

        // Only the first segment of each loaded path is a relation of the
        // models at hand; deeper segments belong to other parents.
        $segments = array_unique(array_map(
            fn (string $relation) => explode('.', $relation)[0],
            $relations
        ));

        foreach ($segments as $segment) {
            // A relationship field may expose the relation under a different
            // name than the Eloquent relation used in eager load paths.
            $field = collect($fields)->first(
                fn (ToOne|ToMany $field): bool => ($field->property ?? $field->name) === $segment || $field->name === $segment
            );

            foreach ($models as $model) {
                if (! $model->relationLoaded($segment)) {
                    continue;
                }

                $related = $model->getRelation($segment);

                if (! $related) {
                    continue;
                }

                $inverse = $field->inverse ?? Str::camel(class_basename($model));

                foreach ($related instanceof Collection ? $related : [$related] as $rel) {
                    if ($rel instanceof Model && $rel->isRelation($inverse)) {
                        $rel->setRelation($inverse, $model);
                    }
                }
            }
        }
    }

    protected function compileSimpleEagerLoads(Context $context, array $included): array
    {
        $relations = [];

        foreach ($this->loadRelations as $relation) {
            if ($relation instanceof Closure) {
                $returnedRelations = $relation($included, $context);
                $relations = array_merge($relations, array_map('strval', (array) $returnedRelations));
            } else {
                $relations[] = $relation;
            }
        }

        return $relations;
    }

    protected function compileWhereEagerLoads(Context $context): array
    {
        $relations = array_map(
            callback: fn ($callable): Closure => fn ($query) => $callable($query, $context),
            array: $this->loadRelationWhere
        );

        return $relations;
    }

    /**
     * Not scoped to the actor: load them through getScopedEagerLoadsFor().
     */
    public function getEagerLoadsFor(string $included, Context $context): array
    {
        $subRelations = [];

        $includes = $this->stringInclude($this->getInclude($context));

        foreach ($this->compileSimpleEagerLoads($context, $includes) as $relation) {
            if (Str::startsWith($relation, "$included.")) {
                $subRelations[] = Str::after($relation, "$included.");
            }
        }

        return $subRelations;
    }

    /**
     * The constrained eager loads beneath a relationship the serializer is
     * loading: keyed by the path below it, with their constraints, as
     * compileWhereEagerLoads() gives the top level.
     *
     * Not scoped to the actor: load them through getScopedEagerLoadsFor().
     */
    public function getWhereEagerLoadsFor(string $included, Context $context): array
    {
        $subRelations = [];

        foreach ($this->loadRelationWhere as $relation => $callable) {
            if (Str::startsWith($relation, "$included.")) {
                $subRelations[Str::after($relation, "$included.")] = fn ($query) => $callable($query, $context);
            }
        }

        return $subRelations;
    }

    /**
     * All the eager loads beneath a relationship the serializer is loading,
     * each scoped by the resource it belongs to.
     *
     * @param AbstractDatabaseResource $resource the resource of the relationship's models
     * @return array<string, callable>
     */
    public function getScopedEagerLoadsFor(string $included, FlarumContext $context, AbstractDatabaseResource $resource): array
    {
        $constrained = $this->getWhereEagerLoadsFor($included, $context);

        return $this->scopeEagerLoads(
            array_unique(array_merge($this->getEagerLoadsFor($included, $context), array_keys($constrained))),
            $context,
            $resource,
            $constrained
        );
    }

    /**
     * From format of: 'relation' => [ ...nested ] to ['relation', 'relation.nested'].
     */
    private function stringInclude(array $include): array
    {
        $relations = [];

        foreach ($include as $relation => $nested) {
            $relations[] = $relation;

            if (is_array($nested)) {
                foreach ($this->stringInclude($nested) as $nestedRelation) {
                    $relations[] = $relation.'.'.$nestedRelation;
                }
            }
        }

        return $relations;
    }
}
