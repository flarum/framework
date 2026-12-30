<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User;

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleted as DiscussionDeleted;
use Flarum\Discussion\Event\Started;
use Flarum\Post\Event\Deleted as PostDeleted;
use Flarum\Post\Event\Posted;
use Illuminate\Contracts\Events\Dispatcher;

class UserMetadataUpdater
{
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Posted::class, $this->whenPostWasPosted(...));
        $events->listen(PostDeleted::class, $this->whenPostWasDeleted(...));
        $events->listen(Started::class, $this->whenDiscussionWasStarted(...));
        $events->listen(DiscussionDeleted::class, $this->whenDiscussionWasDeleted(...));
    }

    public function whenPostWasPosted(Posted $event): void
    {
        $user = $event->post->user;

        // Saving a new discussion has locked its author's row for sharing, so
        // updating it in the same transaction would deadlock with another
        // discussion they are starting.
        $event->post->getConnection()->afterCommit(fn () => $this->updateCommentsCount($user));
    }

    public function whenPostWasDeleted(PostDeleted $event): void
    {
        $discussion = $event->post->discussion;

        if ($event->discussionMetadataUpdated && $discussion && ! $discussion->exists && $discussion->user_id === $event->post->user_id) {
            // The discussion deletion already refreshed this author's count.
            return;
        }

        $this->updateCommentsCount($event->post->user);
    }

    public function whenDiscussionWasStarted(Started $event): void
    {
        $this->updateDiscussionsCount($event->discussion);
    }

    public function whenDiscussionWasDeleted(DiscussionDeleted $event): void
    {
        $this->updateDiscussionsCount($event->discussion);
        $this->updateCommentsCount($event->discussion->user);
    }

    private function updateCommentsCount(?User $user): void
    {
        if ($user?->exists) {
            $user->refreshCommentCount()->save();
        }
    }

    private function updateDiscussionsCount(Discussion $discussion): void
    {
        $user = $discussion->user;

        if ($user?->exists) {
            $user->refreshDiscussionCount()->save();
        }
    }
}
