<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Realtime\Listener;

use Flarum\Api\ApiKey;
use Flarum\Http\AccessToken;
use Flarum\Realtime\Push\Jobs\TerminateConnectionsJob;
use Flarum\Suspend\Event\SessionsTerminated;
use Flarum\User\Event\LoggedOut;
use Flarum\User\Event\OtherSessionsTerminated;
use Flarum\User\Event\PasswordChanged;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Psr\Log\LoggerInterface;

/**
 * Subscriptions are authorized once, when they are made. User-wide terminations
 * also drop sockets whose session is still valid: those reconnect and are
 * authorized again.
 */
class TerminateRevokedConnections
{
    public function __construct(
        protected Queue $queue,
        protected LoggerInterface $logger
    ) {
    }

    public function subscribe(Dispatcher $events): void
    {
        // Log out everywhere deletes its own token as a model first, then the
        // others in bulk, so it needs a termination once they're all gone.
        $events->listen(LoggedOut::class, function (LoggedOut $event): void {
            if ($event->isGlobal) {
                $this->terminateUser($event->user->id);
            }
        });
        $events->listen(PasswordChanged::class, function (PasswordChanged $event): void {
            $this->terminateUser($event->user->id);
        });
        $events->listen(OtherSessionsTerminated::class, function (OtherSessionsTerminated $event): void {
            $this->terminateUser($event->user->id);
        });
        // From flarum/suspend; never dispatched without it.
        $events->listen(SessionsTerminated::class, function (SessionsTerminated $event): void {
            $this->terminateUser($event->user->id);
        });
        // Token types are subclasses, and Eloquent names its events after the
        // concrete class.
        $events->listen('eloquent.deleted: *', function (string $event, array $payload): void {
            $model = $payload[0] ?? null;

            if ($model instanceof AccessToken) {
                $this->push(TerminateConnectionsJob::forToken($model->id));
            } elseif ($model instanceof ApiKey) {
                $this->push(TerminateConnectionsJob::forApiKey($model->id));
            } elseif ($model instanceof User) {
                // Not the Deleted event, which a plain $user->delete() raises but doesn't
                // dispatch. Their tokens go by a foreign-key cascade, without events.
                $this->terminateUser($model->id);
            }
        });
    }

    protected function terminateUser(?int $userId): void
    {
        if ($userId) {
            $this->push(TerminateConnectionsJob::forUser($userId));
        }
    }

    protected function push(TerminateConnectionsJob $job): void
    {
        try {
            $this->queue->push($job);
        } catch (\Throwable $e) {
            // Thrown from inside a logout, this would stop log out everywhere
            // before it deletes the other tokens.
            $this->logger->error(sprintf('Could not queue a termination of websocket connections (%s).', $e::class));
        }
    }
}
