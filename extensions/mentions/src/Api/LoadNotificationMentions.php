<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Mentions\Api;

use Flarum\Api\Context;
use Flarum\Database\Eloquent\Collection;
use Flarum\Extension\ExtensionManager;
use Flarum\Post\CommentPost;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Not through eagerLoadWhere('subject'), which would replace core's own
 * loading of the subjects' relations.
 */
class LoadNotificationMentions
{
    public function __construct(
        protected ExtensionManager $extensions
    ) {
    }

    public function __invoke(Context $context, array $results): void
    {
        $posts = [];

        foreach ($results['models'] as $notification) {
            $subject = $notification->subject;

            // Hiding a post empties its mention relations, so a hidden post's
            // mentions can only be found from its content, as it renders.
            if ($subject instanceof CommentPost && $subject->hidden_at === null && str_contains($subject->parsed_content ?? '', 'MENTION ')) {
                $posts[] = $subject;
            }
        }

        $relations = ['mentionsUsers', 'mentionsGroups', 'mentionsPosts', 'mentionsPosts.user', 'mentionsPosts.discussion'];

        if ($this->extensions->isEnabled('flarum-tags')) {
            $relations[] = 'mentionsTags';
        }

        // The serializer includes what is loaded without checking that the
        // actor can see it, and the formatter shows such users and posts.
        $relations = array_fill_keys($relations, fn (Relation $query) => $query->whereVisibleTo($context->getActor()));

        (new Collection($posts))->loadMissing($relations);
    }
}
