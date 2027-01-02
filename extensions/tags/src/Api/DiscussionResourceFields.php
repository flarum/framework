<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Api;

use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Foundation\ValidationException;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\Tags\Tag;
use Flarum\User\Exception\PermissionDeniedException;
use Illuminate\Contracts\Validation\Factory;

class DiscussionResourceFields
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected Factory $validator,
        protected TranslatorInterface $translator
    ) {
    }

    public function __invoke(): array
    {
        return [
            Schema\Boolean::make('canTag')
                ->get(fn (Discussion $discussion, Context $context): bool => $context->getActor()->can('tag', $discussion)),
            Schema\Relationship\ToMany::make('tags')
                ->description('The discussion\'s tags. Creating a discussion may require a number of primary and secondary tags. A child tag needs its parent tag as well.')
                ->includable()
                // DiscussionPolicy must check even the tags the reader cannot see.
                ->withoutRelatedScope()
                ->get(VisibleTags::get(...))
                ->writable()
                ->required(fn (Context $context, Discussion $discussion): bool => $context->creating() && ! $context->getActor()->hasPermission('bypassTagCounts'))
                ->set(function (Discussion $discussion, array $newTags, Context $context): void {
                    $actor = $context->getActor();

                    $newTagIds = array_map(fn (Tag $tag) => $tag->id, $newTags);
                    $hiddenTags = [];
                    $removedTagIds = [];

                    $primaryParentCount = 0;
                    $secondaryOrPrimaryChildCount = 0;

                    if ($discussion->exists) {
                        $actor->assertCan('tag', $discussion);

                        $oldTags = $discussion->tags()->get();
                        $oldTagIds = $oldTags->pluck('id')->all();

                        // An actor is never sent the tags they can't see, so
                        // the tags they save leave those out. Keep them.
                        $visibleTagIds = VisibleTags::query($context)->whereKey($oldTagIds)->pluck('tags.id')->all();
                        $hiddenTags = $oldTags->except($visibleTagIds)->all();

                        $removedTagIds = array_diff($visibleTagIds, $newTagIds);

                        if (! $removedTagIds && ! array_diff($newTagIds, $visibleTagIds)) {
                            $this->validateParentTags($newTags, $hiddenTags, $context);

                            return;
                        }

                        foreach ($newTags as $tag) {
                            if (! in_array($tag->id, $oldTagIds) && $actor->cannot('addToDiscussion', $tag)) {
                                throw new PermissionDeniedException;
                            }
                        }

                        $discussion->raise(
                            new DiscussionWasTagged($discussion, $actor, $oldTags->all())
                        );
                    }

                    foreach ($newTags as $tag) {
                        if (! $discussion->exists && $actor->cannot('startDiscussion', $tag)) {
                            throw new PermissionDeniedException;
                        }

                        if ($tag->position !== null && $tag->parent_id === null) {
                            $primaryParentCount++;
                        } else {
                            $secondaryOrPrimaryChildCount++;
                        }
                    }

                    if (! $discussion->exists && $primaryParentCount === 0 && $secondaryOrPrimaryChildCount === 0 && ! $actor->hasPermission('startDiscussion')) {
                        throw new PermissionDeniedException;
                    }

                    $this->validateParentTags($newTags, $hiddenTags, $context);
                    $this->validateRemovedTags($removedTagIds, $hiddenTags);

                    if (! $actor->hasPermission('bypassTagCounts')) {
                        $this->validateTagCount('primary', $primaryParentCount);
                        $this->validateTagCount('secondary', $secondaryOrPrimaryChildCount);
                    }

                    $discussion->afterSave(function ($discussion) use ($newTagIds, $removedTagIds): void {
                        if ($discussion->wasRecentlyCreated) {
                            // A new discussion has no pivot rows yet; sync() would read
                            // them first and, on MariaDB 11.6.2+ with snapshot isolation,
                            // later foreign-key inserts can fail with error 1020.
                            $discussion->tags()->attach($newTagIds);
                        } else {
                            // Leaves the hidden tags alone, rather than writing back
                            // ones that may have been removed since they were read.
                            $discussion->tags()->detach($removedTagIds);
                            $discussion->tags()->syncWithoutDetaching($newTagIds);
                        }

                        $discussion->unsetRelation('tags');
                    });
                })
                // The setter stores the tags itself, so skip the default save,
                // which would remove every tag the request didn't send.
                ->save(fn (): null => null),
        ];
    }

    /**
     * @param Tag[] $tags
     * @param Tag[] $hiddenTags The discussion's tags the actor can't see.
     */
    protected function validateParentTags(array $tags, array $hiddenTags, Context $context): void
    {
        $tagIds = array_map(fn (Tag $tag) => $tag->id, [...$tags, ...$hiddenTags]);

        foreach ($tags as $tag) {
            if ($tag->parent_id !== null && ! in_array($tag->parent_id, $tagIds)) {
                $parent = VisibleTags::query($context)->whereKey($tag->parent_id)->value('tags.name');
                $message = $parent === null
                    ? $this->translator->trans('flarum-tags.api.tag_unavailable_message', ['tag' => $tag->name])
                    : $this->translator->trans('flarum-tags.api.parent_tag_required_message', ['tag' => $tag->name, 'parent' => $parent]);

                throw new ValidationException([], ['tags' => $message]);
            }
        }
    }

    /**
     * @param int[] $removedTagIds
     * @param Tag[] $hiddenTags The discussion's tags the actor can't see.
     */
    protected function validateRemovedTags(array $removedTagIds, array $hiddenTags): void
    {
        foreach ($hiddenTags as $tag) {
            if ($tag->parent_id !== null && in_array($tag->parent_id, $removedTagIds)) {
                // Naming the child would reveal a tag the actor can't see.
                throw new ValidationException([], [
                    'tags' => $this->translator->trans('flarum-tags.api.tag_not_removable_message', ['tag' => $tag->parent->name]),
                ]);
            }
        }
    }

    protected function validateTagCount(string $type, int $count): void
    {
        $min = $this->settings->get('flarum-tags.min_'.$type.'_tags');
        $max = $this->settings->get('flarum-tags.max_'.$type.'_tags');
        $key = 'tag_count_'.$type;

        $validator = $this->validator->make(
            [$key => $count],
            [$key => ['numeric', $min === $max ? "size:$min" : "between:$min,$max"]]
        );

        if ($validator->fails()) {
            throw new ValidationException([], ['tags' => $validator->getMessageBag()->first($key)]);
        }
    }
}
