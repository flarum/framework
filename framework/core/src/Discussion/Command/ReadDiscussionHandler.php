<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Discussion\Command;

use Flarum\Discussion\DiscussionRepository;
use Flarum\Discussion\Event\UserDataSaving;
use Flarum\Discussion\UserState;
use Flarum\Foundation\DispatchEventsTrait;
use Flarum\Notification\PostNotificationReader;
use Illuminate\Contracts\Events\Dispatcher;

class ReadDiscussionHandler
{
    use DispatchEventsTrait;

    public function __construct(
        protected Dispatcher $events,
        protected DiscussionRepository $discussions,
        protected PostNotificationReader $notifications
    ) {
    }

    public function handle(ReadDiscussion $command): UserState
    {
        $actor = $command->actor;

        $actor->assertRegistered();

        $discussion = $this->discussions->findOrFail($command->discussionId, $actor);

        $state = $discussion->stateFor($actor);
        $number = (int) $state->last_read_post_number;
        $readAt = $state->last_read_at;

        $state->read($command->lastReadPostNumber);

        $this->events->dispatch(
            new UserDataSaving($state)
        );

        $state->save();

        // Even when the position hasn't moved: some can be left over.
        $this->notifications->readSince($actor, $discussion->id, $number, $readAt);

        $this->dispatchEventsFor($state);

        return $state;
    }
}
