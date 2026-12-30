<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Api;

use Flarum\Api\Context;
use Flarum\Discussion\Discussion;
use Flarum\Tags\Api\Resource\TagResource;
use Flarum\Tags\Tag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use WeakMap;

class VisibleTags
{
    /** @var Tag[]|null */
    protected ?array $pending = [];

    /** @param array<int, bool> $visible */
    protected function __construct(protected array $visible = [])
    {
    }

    public static function get(Discussion|Tag $model, Context $context): mixed
    {
        if ($model instanceof Tag && ! $model->parent_id) {
            return null;
        }

        // The same resources can serve multiple readers in a worker.
        static $batches = new WeakMap();
        $batch = $batches[$context->serializer] ??= new self();
        $relation = $context->field->name;
        if (! $model->relationLoaded($relation)) {
            if ($model instanceof Tag && $context->include === null && isset($batch->visible[$model->parent_id])) {
                return $batch->visible[$model->parent_id]
                    ? $context->resource->getValue($model, $context->field, $context)
                    : null;
            }

            // Keep the buffer's scoped load separate from policy reads. Even
            // linkage needs a query rather than the raw parent_id shortcut.
            return $context->resource->getValue(
                $model->withoutRelations(),
                $context->field,
                $context->withInclude($context->include ?? [])
            );
        }

        $related = $model->getRelation($relation);
        $tags = $model instanceof Tag ? array_filter([$related]) : $related->all();

        foreach ($tags as $tag) {
            $batch->pending[] = $tag;
        }

        return function () use ($batches, $batch, $context, $model, $tags) {
            if ($batch->pending !== null) {
                $batch->resolve($context);
                // Nested includes can reuse decisions, but queue their own models.
                $batches[$context->serializer] = new self($batch->visible);
            }

            $visible = array_filter($tags, fn (Tag $tag): bool => $batch->visible[$tag->id]);

            return $model instanceof Tag ? ($visible[0] ?? null) : array_values($visible);
        };
    }

    /** @return Builder<Tag> */
    public static function query(Context $context): Builder
    {
        /** @var TagResource $resource */
        $resource = $context->api->getResource('tags');
        /** @var Builder<Tag> $query */
        $query = $resource->query($context);

        return $query;
    }

    protected function resolve(Context $context): void
    {
        $tags = new Collection($this->pending);
        $this->pending = null;
        if ($tags->isEmpty()) {
            return;
        }

        $query = self::query($context);

        // The tag resource also loads the reader's state on tag endpoints.
        $tags->loadMissing($query->getEagerLoads());

        $unknown = array_diff_key(array_fill_keys($tags->modelKeys(), false), $this->visible);
        if ($unknown) {
            $ids = $query->whereKey(array_keys($unknown))->toBase()->pluck('tags.id')->all();
            $this->visible += array_fill_keys($ids, true) + $unknown;
        }
    }
}
