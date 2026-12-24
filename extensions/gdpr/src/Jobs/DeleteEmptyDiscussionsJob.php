<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Jobs;

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleting;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;
use Throwable;

class DeleteEmptyDiscussionsJob extends GdprJob
{
    /**
     * Well under a worker's default timeout, 60 seconds.
     */
    public static int $secondsPerJob = 20;

    public int $tries = 3;

    /**
     * @param int[] $discussionIds
     */
    public function __construct(
        private array $discussionIds,
        private ?int $actorId = null
    ) {
        parent::__construct();
    }

    public function handle(ConnectionInterface $connection, Dispatcher $events, Queue $queue, LoggerInterface $logger): void
    {
        $actor = $this->actorId ? User::query()->find($this->actorId) : null;
        $stopAt = microtime(true) + static::$secondsPerJob;
        $waiting = $this->discussionIds;
        $failed = [];
        $exception = null;

        foreach ($this->discussionIds as $id) {
            array_shift($waiting);

            try {
                $this->useReadCommitted($connection);
                $connection->transaction(fn () => $this->deleteDiscussion($id, $actor, $events));
            } catch (Throwable $e) {
                $failed[] = $id;
                $exception = $e;
                $logger->error(
                    sprintf('Could not delete discussion #%d, left without posts by an erasure: %s', $id, $e->getMessage()),
                    ['exception' => $e, 'discussion_id' => $id]
                );
            }

            if (microtime(true) >= $stopAt) {
                break;
            }
        }

        $remaining = [...$waiting, ...$failed];

        // Nothing but failures: let the worker retry, and record it if they persist.
        if ($exception && count($remaining) === count($this->discussionIds)) {
            throw $exception;
        }

        // One job after another, not side by side: each deletion updates its
        // tags' counts, and parallel ones would overwrite each other.
        if ($remaining !== []) {
            $queue->push(new self($remaining, $this->actorId));
        }
    }

    private function deleteDiscussion(int $id, ?User $actor, Dispatcher $events): void
    {
        // Locked, so that a reply can't be added between the check and the deletion.
        $discussion = Discussion::query()->lockForUpdate()->find($id);

        if (! $discussion) {
            return;
        }

        if ($firstPost = $discussion->posts()->oldest('number')->first()) {
            if (! $discussion->first_post_id) {
                Discussion::query()->whereKey($id)->update(['first_post_id' => $firstPost->id]);
            }

            return;
        }

        // Listeners that tell those who could see it, as flarum/realtime does, look
        // that up now, and only moderators can see a discussion without comments.
        Discussion::query()->whereKey($id)->update(['comment_count' => 1]);

        $events->dispatch(new Deleting($discussion, $actor ?? new Guest()));

        $discussion->delete();

        foreach ($discussion->releaseEvents() as $event) {
            if (property_exists($event, 'actor') && ! $event->actor) {
                $event->actor = $actor;
            }

            $events->dispatch($event);
        }
    }
}
