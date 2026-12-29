<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Discussion;

use Flarum\Foundation\DispatchEventsTrait;
use Flarum\Post\Event\Deleted;
use Flarum\Post\Event\Hidden;
use Flarum\Post\Event\Posted;
use Flarum\Post\Event\Restored;
use Flarum\Post\Post;
use Illuminate\Contracts\Events\Dispatcher;

class DiscussionMetadataUpdater
{
    use DispatchEventsTrait;

    public function __construct(protected Dispatcher $events)
    {
    }

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Posted::class, $this->whenPostWasPosted(...));
        $events->listen(Deleted::class, $this->whenPostWasDeleted(...));
        $events->listen(Hidden::class, $this->whenPostWasHidden(...));
        $events->listen(Restored::class, $this->whenPostWasRestored(...));
    }

    public function whenPostWasPosted(Posted $event): void
    {
        $discussion = $event->post->discussion;

        if ($discussion?->exists) {
            $discussion->refreshCommentCount();
            $discussion->refreshLastPost();
            $discussion->refreshParticipantCount();
            $discussion->save();
        }
    }

    public function whenPostWasDeleted(Deleted $event): void
    {
        $discussion = $event->post->discussion;

        if ($event->discussionMetadataUpdated || ! $discussion?->exists) {
            return;
        }

        $discussion->withDeletionLock(function (?Discussion $current) use ($discussion, $event): void {
            if (! $current) {
                $discussion->exists = false;

                return;
            }

            $event->post->setRelation('discussion', $current);
            $this->updateAfterPostDeletion($event);
        });
    }

    /** @internal Call while holding the discussion's deletion lock. */
    public function updateAfterPostDeletion(Deleted $event): void
    {
        $event->discussionMetadataUpdated = true;
        $discussion = $event->post->discussion;

        // Saving a zero comment count before deletion would hide the discussion from deletion listeners.
        if ($discussion?->exists && $discussion->posts()->doesntExist() && $discussion->delete()) {
            $discussion->getConnection()->afterCommit(fn () => $this->dispatchEventsFor($discussion, $event->actor));

            return;
        }

        $this->removePost($event->post);
    }

    public function whenPostWasHidden(Hidden $event): void
    {
        $this->removePost($event->post);
    }

    public function whenPostWasRestored(Restored $event): void
    {
        $discussion = $event->post->discussion;

        if ($discussion?->exists) {
            $discussion->refreshCommentCount();
            $discussion->refreshParticipantCount();
            $discussion->refreshLastPost();
            $discussion->save();
        }
    }

    protected function removePost(Post $post): void
    {
        $discussion = $post->discussion;

        if ($discussion?->exists) {
            $discussion->refreshCommentCount();
            $discussion->refreshParticipantCount();

            if ($discussion->last_post_id === null || $discussion->last_post_id == $post->id) {
                $discussion->refreshLastPost();
            }

            $discussion->save();
        }
    }
}
