<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Subscriptions\Listener;

use Flarum\Approval\Event\PostWasApproved;
use Flarum\Post\Event\Posted;
use Flarum\Subscriptions\Job\SendReplyNotification;
use Illuminate\Contracts\Queue\Queue;

class SendNotificationWhenReplyIsPosted
{
    public function __construct(
        protected Queue $queue
    ) {
    }

    public function handle(Posted|PostWasApproved $event): void
    {
        $post = $event->post;

        $this->queue->push(new SendReplyNotification(
            $post,
            $post->is_private || $post->hidden_at ? null : $this->previousReplyNumber($event),
            $event instanceof PostWasApproved
        ));
    }

    protected function previousReplyNumber(Posted|PostWasApproved $event): int
    {
        $post = $event->post;
        $replies = $post->discussion->comments()->whereKeyNot($post->id);

        // Replies posted at the same moment see each other here. Only the
        // earlier one counts, or neither would alert anybody.
        if ($event instanceof Posted) {
            $replies->where('number', '<', $post->number);
        }

        return (int) $replies->orderByDesc('number')->value('number');
    }
}
