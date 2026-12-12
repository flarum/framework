<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Data;

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleting;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Support\Arr;
use RuntimeException;

class Posts extends Type
{
    // Bound the number of rescans if the author keeps posting during erasure.
    private const DELETE_PASSES = 10;
    private const DISCUSSIONS_PER_TRANSACTION = 100;

    /** @var array<int, int>|null First and last post IDs still present in the current chunk, keyed by ID. */
    private ?array $existingPostIds = null;

    /** @var list<object>|null */
    private ?array $pendingEvents = null;

    public static function piiFields(): array
    {
        return ['ip_address'];
    }

    public function export(): ?array
    {
        $exportData = [];

        Post::query()
            ->where('user_id', $this->user->id)
            ->where('type', 'comment')
            ->where('is_private', false) // We don't export posts marked as private, extensions which handle the private flag must export as neccessary
            ->whereVisibleTo($this->user)
            ->orderBy('created_at', 'asc')
            ->each(function (Post $post) use (&$exportData) {
                $exportData[] = ["posts/post-{$post->id}.json" => $this->encodeForExport($this->sanitize($post))];
            });

        return $exportData;
    }

    protected function sanitize(Post $post): array
    {
        return Arr::only($post->toArray(), [
            'content', 'created_at',
            'ip_address', 'discussion_id',
        ]);
    }

    public function anonymize(): void
    {
        Post::query()
            ->where('user_id', $this->user->id)
            ->update(['ip_address' => null]);
    }

    public function delete(): void
    {
        $db = (new Post())->getConnection();

        for ($pass = 0; $pass < self::DELETE_PASSES; $pass++) {
            $discussionIds = Post::query()
                ->where('user_id', $this->user->id)
                ->orderBy('discussion_id')
                ->distinct()
                ->pluck('discussion_id')
                ->all();

            if ($discussionIds === []) {
                return;
            }

            foreach (array_chunk($discussionIds, self::DISCUSSIONS_PER_TRANSACTION) as $ids) {
                $this->deleteChunk($db, array_map('intval', $ids));
            }
        }

        if (Post::query()->where('user_id', $this->user->id)->exists()) {
            throw new RuntimeException(sprintf(
                'Posts of user %d are still present after %d deletion passes.',
                $this->user->id,
                self::DELETE_PASSES
            ));
        }
    }

    /**
     * Keep post deletion and discussion metadata in one transaction so a
     * failed refresh leaves the posts available for retry.
     *
     * @param list<int> $discussionIds
     */
    protected function deleteChunk(Connection $db, array $discussionIds): void
    {
        $db->transaction(function () use ($db, $discussionIds) {
            $refreshed = [];

            $deleted = Post::deleteWithEvents(
                Post::query()
                    ->where('user_id', $this->user->id)
                    ->whereIn('discussion_id', $discussionIds),
                function ($targets) use (&$refreshed) {
                    $refreshed = (clone $targets)->select('posts.discussion_id')->distinct()->pluck('discussion_id')->all();

                    Notification::query()
                        ->whereSubjectModel(Post::class)
                        ->whereIn('subject_id', $targets)
                        ->delete();

                    return $targets->delete();
                },
                [$this->user->id],
                null,
                $discussionIds,
            );

            if ($deleted) {
                $events = $this->refreshDiscussions($refreshed);

                if ($events !== []) {
                    $db->afterCommit(static function () use ($events) {
                        $dispatcher = resolve(Dispatcher::class);

                        $tags = [];

                        foreach ($events as $event) {
                            $discussion = $event->discussion ?? null;

                            // Tag listeners adjust counts in memory. Share their updates
                            // without reloading tags that may have since been deleted.
                            if ($discussion instanceof Discussion && $discussion->relationLoaded('tags')) {
                                $discussionTags = $discussion->tags;

                                foreach ($discussionTags as $key => $tag) {
                                    $tags[$tag->id] ??= $tag;
                                    $discussionTags[$key] = $tags[$tag->id];
                                }
                            }

                            $dispatcher->dispatch($event);
                        }
                    });
                }
            }
        }, Post::conflictAttempts($db));
    }

    /**
     * @param list<int> $discussionIds
     * @return list<object> The domain events to dispatch once the chunk commits.
     */
    protected function refreshDiscussions(array $discussionIds): array
    {
        $discussions = Discussion::query()->whereIn('id', $discussionIds)->orderBy('id')->get();

        // The chunk's first and last posts are looked up together: one query
        // per discussion would be an N+1.
        $postIds = $discussions
            ->flatMap(fn (Discussion $discussion) => [$discussion->first_post_id, $discussion->last_post_id])
            ->filter()
            ->unique()
            ->values()
            ->all();

        $this->existingPostIds = $postIds
            ? array_flip(array_map('intval', Post::query()->whereIn('id', $postIds)->pluck('id')->all()))
            : [];

        $this->pendingEvents = [];

        try {
            foreach ($discussions as $discussion) {
                $this->refreshDiscussion($discussion);
            }

            return $this->pendingEvents;
        } finally {
            $this->existingPostIds = $this->pendingEvents = null;
        }
    }

    protected function refreshDiscussion(Discussion $discussion): void
    {
        if (! $discussion->posts()->exists()) {
            $this->deleteDiscussion($discussion);

            return;
        }

        // Replacing the opening post must preserve the discussion's author.
        if (! $this->postExists($discussion->first_post_id)) {
            $discussion->first_post_id = $discussion->posts()->where('type', 'comment')->oldest('number')->value('id');
        }

        if (! $this->postExists($discussion->last_post_id)) {
            $discussion->refreshLastPost();
        }

        $discussion->refreshCommentCount();
        $discussion->refreshParticipantCount();
        $discussion->save();
    }

    private function postExists(?int $id): bool
    {
        return $id !== null && ($this->existingPostIds === null
            ? Post::query()->whereKey($id)->exists()
            : isset($this->existingPostIds[$id]));
    }

    protected function deleteDiscussion(Discussion $discussion): void
    {
        $dispatcher = resolve(Dispatcher::class);
        $actor = $this->erasureRequest->processedBy ?? $this->user;

        $dispatcher->dispatch(new Deleting($discussion, $actor, []));

        $discussion->delete();

        foreach ($discussion->releaseEvents() as $event) {
            if (! is_object($event)) {
                continue;
            }

            if (property_exists($event, 'actor') && ! $event->actor) {
                $event->actor = $actor;
            }

            if ($this->pendingEvents === null) {
                $dispatcher->dispatch($event);
            } else {
                $this->pendingEvents[] = $event;
            }
        }
    }
}
