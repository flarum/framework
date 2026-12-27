<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags;

use Flarum\Database\AbstractModel;
use Flarum\Http\BatchSlugDriverInterface;
use Flarum\Http\SlugDriverInterface;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * @implements SlugDriverInterface<Tag>
 * @implements BatchSlugDriverInterface<Tag>
 */
class Utf8SlugDriver implements SlugDriverInterface, BatchSlugDriverInterface
{
    public function __construct(
        protected TagRepository $repository
    ) {
    }

    /**
     * @param Tag $instance
     */
    public function toSlug(AbstractModel $instance): string
    {
        return $instance->slug;
    }

    /**
     * Callers pass both decoded slugs (API ids, filter values) and encoded ones
     * (forum route parameters). A slug can itself hold a "+" or a percent escape,
     * so it is only decoded when no tag has it as given.
     *
     * @return Tag
     */
    public function fromSlug(string $slug, User $actor): AbstractModel
    {
        $decoded = rawurldecode($slug);

        /** @var Tag $tag */
        $tag = ($decoded !== $slug ? $this->queryBySlug($slug, $actor)->first() : null)
            ?? $this->queryBySlug($decoded, $actor)->firstOrFail();

        return $tag;
    }

    public function fromSlugs(array $slugs, User $actor): Collection
    {
        $found = $this->findKeyedByInput(array_combine($slugs, $slugs), $actor);

        $encoded = [];
        foreach ($slugs as $slug) {
            $decoded = rawurldecode($slug);

            if ($decoded !== $slug && ! $found->has($slug)) {
                $encoded[$slug] = $decoded;
            }
        }

        return $found->union($this->findKeyedByInput($encoded, $actor));
    }

    /**
     * @param string|string[] $slug
     * @return Builder<Tag>
     */
    protected function queryBySlug(string|array $slug, User $actor): Builder
    {
        return $this->repository
            ->query()
            ->whereIn('slug', (array) $slug)
            ->whereVisibleTo($actor);
    }

    /**
     * @param array<string, string> $slugs Slugs to look for, keyed by the caller's input.
     * @return Collection<string, Tag> Tags keyed by the caller's input.
     */
    protected function findKeyedByInput(array $slugs, User $actor): Collection
    {
        /** @var Collection<string, Tag> $map */
        $map = new Collection();

        if ($slugs === []) {
            return $map;
        }

        // The lookup is keyed case-insensitively: Flarum's default collation
        // (utf8mb4_unicode_ci) makes the WHERE IN match differently-cased slugs,
        // so a query for "Extensions" can return the stored "extensions" row.
        // Keying on the raw stored slug would then miss the input entry and
        // raise "Undefined array key". Fold both sides to compare like-for-like.
        $foldedToInputs = [];
        foreach ($slugs as $input => $slug) {
            $foldedToInputs[mb_strtolower($slug)][] = $input;
        }

        /** @var Tag $tag */
        foreach ($this->queryBySlug(array_values($slugs), $actor)->get() as $tag) {
            // Fall back to the tag's own slug if the folded input is somehow
            // absent, so a returned row is never dropped and never warns.
            foreach ($foldedToInputs[mb_strtolower($tag->slug)] ?? [$tag->slug] as $input) {
                $map[$input] = $tag;
            }
        }

        return $map;
    }
}
