<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Pusher\Listener;

use Flarum\Post\Event\Posted;
use Flarum\Pusher\SendNewPostJob;
use Illuminate\Contracts\Queue\Queue;

class PushNewPost
{
    public function __construct(
        protected Queue $queue
    ) {
    }

    public function handle(Posted $event): void
    {
        $this->queue->push(new SendNewPostJob($event->post));
    }
}
