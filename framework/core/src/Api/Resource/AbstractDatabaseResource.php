<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Api\Resource;

use Flarum\Api\Context as FlarumContext;
use Flarum\Api\Schema\Attribute as FlarumAttribute;
use Flarum\Api\Schema\Contracts\RelationAggregator;
use Flarum\Database\IntegerKey;
use Flarum\Foundation\ValidationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use RuntimeException;
use Tobyz\JsonApiServer\Context;
use Tobyz\JsonApiServer\Pagination\OffsetPagination;
use Tobyz\JsonApiServer\Schema\Field\Attribute;
use Tobyz\JsonApiServer\Schema\Field\Field;
use Tobyz\JsonApiServer\Schema\Field\Relationship;
use Tobyz\JsonApiServer\Schema\Field\ToMany;
use Tobyz\JsonApiServer\Schema\Type\DateTime;

/**
 * @template M of Model
 * @extends AbstractResource<M>
 */
abstract class AbstractDatabaseResource extends AbstractResource implements
    Contracts\Findable,
    Contracts\Listable,
    Contracts\Countable,
    Contracts\Paginatable,
    Contracts\Creatable,
    Contracts\Updatable,
    Contracts\Deletable
{
    abstract public function model(): string;

    /**
     * @param M $model
     * @param FlarumContext $context
     */
    public function resource(object $model, Context $context): ?string
    {
        $baseModel = $this->model();

        if ($model instanceof $baseModel) {
            return $this->type();
        }

        return null;
    }

    /**
     * @param M $model
     * @param FlarumContext $context
     */
    public function getId(object $model, Context $context): string
    {
        return $model->getKey();
    }

    /**
     * @param M $model
     * @param FlarumContext $context
     */
    public function getValue(object $model, Field $field, Context $context): mixed
    {
        if ($field instanceof Relationship) {
            return $this->getRelationshipValue($model, $field, $context);
        }

        return $this->getAttributeValue($model, $field, $context);
    }

    /**
     * @param M $model
     * @param FlarumContext $context
     */
    protected function getAttributeValue(Model $model, Field $field, Context $context): mixed
    {
        if ($field instanceof RelationAggregator && ($aggregate = $field->getRelationAggregate())) {
            $relationName = $aggregate['relation'];

            if (! $model->isRelation($relationName)) {
                return $model->getAttribute($this->property($field));
            }

            /** @var Relationship|null $relationship */
            $relationship = collect($context->fields($this))->first(fn ($f): bool => $f->name === $relationName);

            // A model that already has the value has nothing to load, so it
            // must not be queued: only load() empties the queue.
            if (! $model->hasAttribute($this->property($field))) {
                EloquentBuffer::add($model, $relationName, $aggregate);
            }

            return function () use ($model, $relationName, $relationship, $field, $context, $aggregate) {
                if (! $model->hasAttribute($this->property($field))) {
                    EloquentBuffer::load($model, $relationName, $relationship, $context, $aggregate);
                }

                return $model->getAttribute($this->property($field));
            };
        }

        return $model->getAttribute($this->property($field));
    }

    /**
     * @param M $model
     * @param FlarumContext $context
     */
    protected function getRelationshipValue(Model $model, Relationship $field, Context $context): mixed
    {
        $method = $this->method($field);

        if ($model->isRelation($method)) {
            $relation = $model->$method();

            // If this is a belongs-to relationship, and we only need to get the ID
            // for linkage, then we don't have to actually load the relation because
            // the ID is stored in a column directly on the model. We will mock up a
            // related model with the value of the ID filled.
            if ($relation instanceof BelongsTo && $context->include === null) {
                if ($key = $model->getAttribute($relation->getForeignKeyName())) {
                    if ($relation instanceof MorphTo) {
                        $morphType = $model->{$relation->getMorphType()};
                        $related = $relation->createModelByType($morphType);
                    } else {
                        $related = $relation->getRelated();
                    }

                    return $related->newInstance()->forceFill([$related->getKeyName() => $key]);
                }

                return null;
            }

            // A model whose relation is already loaded has nothing to load, so
            // it must not be queued: only load() empties the queue.
            if (! $model->relationLoaded($method)) {
                EloquentBuffer::add($model, $method);
            }

            return function () use ($model, $method, $field, $context) {
                if (! $model->relationLoaded($method)) {
                    EloquentBuffer::load($model, $method, $field, $context);
                }

                $data = $model->getRelation($method);

                return $data instanceof Collection ? $data->all() : $data;
            };
        }

        return $this->getAttributeValue($model, $field, $context);
    }

    /**
     * @param FlarumContext $context
     */
    public function query(Context $context): object
    {
        $query = $this->newModel($context)->query();

        $this->scope($query, $context);

        return $query;
    }

    /**
     * Hook to scope a query for this resource.
     *
     * @param Builder<M> $query
     * @param FlarumContext $context
     */
    public function scope(Builder $query, Context $context): void
    {
    }

    /**
     * @param Builder<M> $query
     * @param FlarumContext $context
     */
    public function results(object $query, Context $context): iterable
    {
        if ($results = $context->getSearchResults()) {
            return $results->getResults();
        }

        return $query->get();
    }

    /**
     * @param Builder<M> $query
     */
    public function paginate(object $query, OffsetPagination $pagination): void
    {
        $query->take($pagination->limit)->skip($pagination->offset);
    }

    /**
     * @param Builder<M> $query
     * @param FlarumContext $context
     */
    public function count(object $query, Context $context): ?int
    {
        if ($results = $context->getSearchResults()) {
            return $results->getTotalResults();
        }

        return $query->toBase()->getCountForPagination();
    }

    /**
     * @param FlarumContext $context
     */
    public function find(string $id, Context $context): ?object
    {
        $query = $this->query($context);

        if (! $this->idCanBeKey($query->getModel(), $id)) {
            return null;
        }

        return $query->find($id);
    }

    /**
     * An integer key only matches digits, and on PostgreSQL only within the
     * key column's range (see IntegerKey); anything else is answered as not
     * found.
     */
    protected function idCanBeKey(Model $model, string $id): bool
    {
        return $model->getKeyType() !== 'int' || IntegerKey::fits($model, $id);
    }

    /**
     * @param M $model
     * @param FlarumContext $context
     * @throws \Exception
     */
    public function setValue(object $model, Field $field, mixed $value, Context $context): void
    {
        if ($field instanceof Relationship) {
            $method = $this->method($field);
            $relation = $model->$method();

            // If this is a belongs-to relationship, then the ID is stored on the
            // model itself, so we can set it here.
            if ($relation instanceof BelongsTo) {
                $relation->associate($value);
            }

            return;
        }

        // Mind-blowingly, Laravel discards timezone information when storing
        // dates in the database. Since the API can receive dates in any
        // timezone, we will need to convert it to the app's configured
        // timezone ourselves before storage.
        if (
            $field instanceof Attribute &&
            $field->type instanceof DateTime &&
            $value instanceof \DateTimeInterface
        ) {
            $value = \DateTime::createFromInterface($value)->setTimezone(
                new \DateTimeZone(config('app.timezone')),
            );
        }

        $model->setAttribute($this->property($field), $value);
    }

    /**
     * @param M $model
     * @param FlarumContext $context
     */
    public function saveValue(object $model, Field $field, mixed $value, Context $context): void
    {
        if ($field instanceof ToMany) {
            $method = $this->method($field);
            $relation = $model->$method();

            if ($relation instanceof BelongsToMany) {
                $relation->sync(new Collection($value));
            }
        }
    }

    /**
     * @param M $model
     * @param FlarumContext $context
     */
    public function create(object $model, Context $context): object
    {
        $this->saveUniqueModel($model, $context);

        return $model;
    }

    /**
     * @param M $model
     * @param FlarumContext $context
     */
    public function update(object $model, Context $context): object
    {
        $this->saveUniqueModel($model, $context);

        return $model;
    }

    /**
     * Another request can store the same value between validation and saving.
     * The database then refuses this one, which is the same validation error.
     *
     * @param M $model
     * @param FlarumContext $context
     * @throws ValidationException
     */
    protected function saveUniqueModel(Model $model, Context $context): void
    {
        $connection = $model->getConnection();
        $save = fn () => $this->saveModel($model, $context);

        try {
            // PostgreSQL refuses every query after a failed one in the same
            // transaction, so without a savepoint the values couldn't be checked.
            if ($connection->transactionLevel() > 0 && $this->uniqueFields($context) !== []) {
                $connection->transaction($save);
            } else {
                $save();
            }
        } catch (UniqueConstraintViolationException $e) {
            $table = $connection->getQueryGrammar()->wrapTable($model->getTable());

            // Saving also runs listeners, whose own queries can fail.
            $errors = Str::startsWith($e->getSql(), ["insert into $table ", "update $table "])
                ? $this->takenValueErrors($model, $context)
                : [];

            throw $errors === [] ? $e : new ValidationException($errors);
        }
    }

    /**
     * @param FlarumContext $context
     * @return array<FlarumAttribute>
     */
    protected function uniqueFields(Context $context): array
    {
        return array_filter(
            $context->fields($this),
            fn (Field $field): bool => $field instanceof FlarumAttribute && $field->getUniqueRules($context) !== []
        );
    }

    /**
     * Check the values being saved, which may not be the ones in the request,
     * against the unique rules of their fields.
     *
     * @param M $model
     * @param FlarumContext $context
     * @return array<string, string>
     */
    protected function takenValueErrors(Model $model, Context $context): array
    {
        $values = $rules = $messages = $attributes = [];

        foreach ($this->uniqueFields($context) as $field) {
            $property = $this->property($field);
            $value = $model->getAttributes()[$property] ?? null;

            // Unique indexes allow any number of nulls; the rule doesn't.
            if ($value === null || ! $model->isDirty($property)) {
                continue;
            }

            $values[$field->name] = $value;
            $rules[$field->name] = $field->getUniqueRules($context);
            $messages = array_merge($messages, $field->getValidationMessages($context));
            $attributes = array_merge($attributes, $field->getValidationAttributes($context));
        }

        $errors = $this->validationFactory()->make($values, $rules, $messages, $attributes)->errors()->messages();

        return array_map(fn (array $messages): string => implode(' ', $messages), $errors);
    }

    /**
     * @param M $model
     * @param FlarumContext $context
     */
    protected function saveModel(Model $model, Context $context): void
    {
        $model->save();
    }

    /**
     * @param M $model
     * @param FlarumContext $context
     */
    public function delete(object $model, Context $context): void
    {
        $model->delete();
    }

    /**
     * Get the model property that a field represents.
     */
    protected function property(Field $field): string
    {
        return $field->property ?: Str::snake($field->name);
    }

    /**
     * Get the model method that a field represents.
     */
    protected function method(Field $field): string
    {
        return $field->property ?: $field->name;
    }

    /** @inheritDoc */
    public function newModel(Context $context): object
    {
        return new ($this->model());
    }

    final public function filters(): array
    {
        throw new RuntimeException('Not supported in Flarum, please use a model searcher instead https://docs.flarum.org/extend/search.');
    }

    /**
     * Change the request data before it is validated. The returned data is what is validated and saved.
     *
     * @param FlarumContext $context
     */
    public function mutateDataBeforeValidation(Context $context, array $data): array
    {
        return $data;
    }
}
