<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Database;

use Flarum\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Base model class, building on Eloquent.
 *
 * Adds the ability for custom relations to be added to a model during runtime.
 * These relations behave in the same way that you would expect; they can be
 * queried, eager loaded, and accessed as an attribute.
 */
abstract class AbstractModel extends Eloquent
{
    /**
     * Indicates if the model should be timestamped. Turn off by default.
     *
     * @var bool
     */
    public $timestamps = false;

    /**
     * An array of callbacks to be run once after the model is saved.
     *
     * @var callable[]
     */
    protected array $afterSaveCallbacks = [];

    /**
     * An array of callbacks to be run once after the model is deleted.
     *
     * @var callable[]
     */
    protected array $afterDeleteCallbacks = [];

    /**
     * @internal
     */
    public static array $customCasts = [];

    /**
     * @internal
     */
    public static array $defaults = [];

    /**
     * One index request resolved casts over 130,000 times. Reuse them only
     * for identical instance casts and key settings to prevent leaks.
     * Casts from Extend\Model take precedence over query-time casts.
     *
     * @var array<class-string, array{
     *     instance: array<string, string>,
     *     incrementing: bool,
     *     keyName: string,
     *     keyType: string,
     *     resolved: array<string, string>
     * }>
     */
    protected static array $castsCache = [];

    /**
     * An alias for the table name, used in queries.
     *
     * @internal
     */
    protected ?string $tableAlias = null;

    /**
     * If a model has unique keys, they should be defined here.
     *
     * @var array<string>|null
     */
    public ?array $uniqueKeys = null;

    public static function boot()
    {
        parent::boot();

        static::saved(function (self $model): void {
            foreach ($model->releaseAfterSaveCallbacks() as $callback) {
                $callback($model);
            }
        });

        static::deleted(function (self $model): void {
            foreach ($model->releaseAfterDeleteCallbacks() as $callback) {
                $callback($model);
            }
        });
    }

    public function __construct(array $attributes = [])
    {
        $this->attributes = [];

        foreach (array_merge(array_reverse(class_parents($this)), [static::class]) as $class) {
            $this->attributes = array_merge($this->attributes, Arr::get(static::$defaults, $class, []));
        }

        $this->attributes = array_map(function ($item) {
            return is_callable($item) ? $item($this) : $item;
        }, $this->attributes);

        parent::__construct($attributes);
    }

    public function getCasts(): array
    {
        $cached = static::$castsCache[static::class] ?? null;
        $incrementing = $this->getIncrementing();
        $keyName = $this->getKeyName();
        $keyType = $this->getKeyType();

        if ($cached !== null
            && $cached['instance'] === $this->casts
            && $cached['incrementing'] === $incrementing
            && $cached['keyName'] === $keyName
            && $cached['keyType'] === $keyType
        ) {
            // Share the array so subsequent cache hits can skip comparing each cast.
            $this->casts = $cached['instance'];

            return $cached['resolved'];
        }

        $casts = parent::getCasts();

        foreach (array_merge(array_reverse(class_parents($this)), [static::class]) as $class) {
            $casts = array_merge($casts, Arr::get(static::$customCasts, $class, []));
        }

        static::$castsCache[static::class] = [
            'instance' => $this->casts,
            'incrementing' => $incrementing,
            'keyName' => $keyName,
            'keyType' => $keyType,
            'resolved' => $casts,
        ];

        return $casts;
    }

    /**
     * Only carry query overrides to a subtype, which may declare its own casts.
     *
     * @return array<string, string>
     */
    protected function getQueryCasts(): array
    {
        static $declared = [];
        $declared[static::class] ??= (new static)->casts;

        return array_diff_assoc($this->casts, $declared[static::class]);
    }

    /**
     * Discard the resolved casts, so that newly registered ones are picked up.
     *
     * @internal
     */
    public static function flushCastsCache(): void
    {
        static::$castsCache = [];
    }

    /**
     * Register a callback to be run once after the model is saved.
     */
    public function afterSave(callable $callback): void
    {
        $this->afterSaveCallbacks[] = $callback;
    }

    /**
     * Register a callback to be run once after the model is deleted.
     */
    public function afterDelete(callable $callback): void
    {
        $this->afterDeleteCallbacks[] = $callback;
    }

    /**
     * @return callable[]
     */
    public function releaseAfterSaveCallbacks(): array
    {
        $callbacks = $this->afterSaveCallbacks;

        $this->afterSaveCallbacks = [];

        return $callbacks;
    }

    /**
     * @return callable[]
     */
    public function releaseAfterDeleteCallbacks(): array
    {
        $callbacks = $this->afterDeleteCallbacks;

        $this->afterDeleteCallbacks = [];

        return $callbacks;
    }

    /**
     * @inheritDoc
     */
    public function newModelQuery()
    {
        /** @var \Illuminate\Database\Eloquent\Builder<static> $query */
        $query = parent::newModelQuery();

        if ($this->tableAlias) {
            $query->from($this->getTable().' as '.$this->tableAlias);
        }

        return $query;
    }

    public function qualifyColumn($column)
    {
        if (Str::contains($column, '.')) {
            return $column;
        }

        return ($this->tableAlias ?? $this->getTable()).'.'.$column;
    }

    public function withTableAlias(callable $callback): mixed
    {
        static $aliasCount = 0;
        $this->tableAlias = 'flarum_reserved_'.++$aliasCount;

        $result = $callback();

        $this->tableAlias = null;

        return $result;
    }

    // @phpstan-ignore-next-line
    public function newCollection(array $models = []): Collection
    {
        // @phpstan-ignore-next-line
        return new Collection($models);
    }

    public function __sleep()
    {
        // Closures cannot be serialized.
        // We should not need them if we are serializing a model.
        $this->afterSaveCallbacks = [];
        $this->afterDeleteCallbacks = [];

        return parent::__sleep();
    }
}
