<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Push\Jobs;

use Flarum\Realtime\Push\OriginSocket;
use Flarum\Realtime\Push\ServerReachability;
use Flarum\User\User;
use Pusher\Pusher;
use Throwable;

class SendOwnStateJob extends Job
{
    private ?string $originSocket = null;

    public function __construct(
        private int $userId,
        private string $event,
        private array $data,
        private bool $withNotificationCounts = false,
        ?string $originSocket = null
    ) {
        parent::__construct();

        $this->originSocket = $originSocket ?? OriginSocket::current();
    }

    public function handle(Pusher $pusher, ServerReachability $server): void
    {
        // On a worker too: reading a discussion queues one of these on every scroll.
        if ($server->isUnreachable()) {
            return;
        }

        $data = $this->data;

        // Counted when the job runs, so a queue delay can't send stale ones.
        if ($this->withNotificationCounts) {
            if (! $user = User::query()->find($this->userId)) {
                return;
            }

            $data['unreadNotificationCount'] = $user->getUnreadNotificationCount();
            $data['newNotificationCount'] = $user->getNewNotificationCount();
        }

        try {
            $pusher->trigger(
                "private-user={$this->userId}",
                $this->event,
                $data,
                $this->originSocket ? ['socket_id' => $this->originSocket] : []
            );
        } catch (Throwable $e) {
            // On the sync queue this runs inside the request: a push must not fail what the user did.
            $server->report($e);
        }
    }
}
