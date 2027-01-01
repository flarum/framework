<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tags\Api;

use Flarum\Api\Context;
use Flarum\Database\Eloquent\Collection;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;

/**
 * DiscussionPolicy reads the tags of every discussion that is a notification's
 * subject, or whose post is. Loaded unscoped, as the policy must check even the
 * tags the reader cannot see; VisibleTags leaves those out of the response.
 *
 * Not through eagerLoadWhere('subject'), which would replace core's own
 * loading of the subjects' relations.
 */
class LoadNotificationDiscussionTags
{
    public function __invoke(Context $context, array $results): void
    {
        $discussions = [];

        foreach ($results['models'] as $notification) {
            $subject = $notification->subject;
            $discussion = $subject instanceof Post ? $subject->discussion : $subject;

            if ($discussion instanceof Discussion) {
                $discussions[] = $discussion;
            }
        }

        (new Collection($discussions))->loadMissing('tags');
    }
}
