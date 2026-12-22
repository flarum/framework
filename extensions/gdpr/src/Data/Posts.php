<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\Data;

use Flarum\Discussion\Discussion;
use Flarum\Gdpr\Jobs\DeleteEmptyDiscussionsJob;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Queue\AbstractJob;
use Flarum\Search\Job\IndexJob;
use Flarum\Search\SearchManager;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Psr\Log\LoggerInterface;
use Throwable;

class Posts extends Type
{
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
        $posts = Post::query()->where('user_id', $this->user->id);

        // Deleting the posts in one query skips everything that normally happens
        // when a post is deleted, so note which discussions to update.
        $discussionIds = (clone $posts)->distinct()->pluck('discussion_id')->all();

        // Deleting by primary key keeps the delete from locking the rest of the
        // notifications table, which has no index on its subject.
        Notification::query()
            ->whereSubjectModel(Post::class)
            ->whereIn('subject_id', (clone $posts)->select('id'))
            ->select('id')
            ->chunkById(1000, function (Collection $notifications) {
                Notification::query()->whereKey($notifications->modelKeys())->delete();
            });

        $posts->delete();

        foreach (array_chunk($discussionIds, 1000) as $ids) {
            $this->updateDiscussions($ids);
        }

        $this->user->getConnection()->afterCommit(fn () => $this->afterCommit($discussionIds));
    }

    /**
     * In bulk, because replies to these discussions wait for the erasure's
     * transaction to end.
     *
     * @param int[] $ids
     */
    protected function updateDiscussions(array $ids): void
    {
        $discussions = fn () => Discussion::query()->whereKey($ids)->toBase();
        $posts = fn () => Post::query()->whereColumn('posts.discussion_id', 'discussions.id')->where('type', 'comment');
        $comments = fn () => $posts()->where('is_private', false)->whereNull('hidden_at');
        $lastComment = fn (string $column) => $comments()->latest()->latest('id')->limit(1)->select($column)->toBase();
        $post = fn (string $column) => fn (Builder $query) => $query->select('id')->from('posts')->whereColumn('posts.id', "discussions.$column");

        $discussions()->update([
            'comment_count' => $comments()->selectRaw('count(*)')->toBase(),
            'participant_count' => $posts()->where('is_private', false)->selectRaw('count(distinct user_id)')->toBase(),
        ]);

        // Their opening post is gone, so start at the first post that is
        // left. Only the post: the discussion is still the one they started.
        $discussions()->whereNotExists($post('first_post_id'))->update([
            'first_post_id' => $posts()->oldest('number')->limit(1)->select('id')->toBase(),
        ]);

        $discussions()->whereNotExists($post('last_post_id'))->whereExists($comments()->toBase())->update([
            'last_post_id' => $lastComment('id'),
            'last_post_number' => $lastComment('number'),
            'last_posted_at' => $lastComment('created_at'),
            'last_posted_user_id' => $lastComment('user_id'),
        ]);
    }

    /**
     * Deleting a discussion takes a few milliseconds and locks its tags, so it
     * can't be part of the erasure.
     *
     * @param int[] $discussionIds
     */
    protected function afterCommit(array $discussionIds): void
    {
        try {
            $emptyIds = [];

            foreach (array_chunk($discussionIds, 1000) as $ids) {
                array_push($emptyIds, ...Discussion::query()->whereKey($ids)->whereDoesntHave('posts')->pluck('id')->all());
            }

            $this->updateSearchIndex(array_diff($discussionIds, $emptyIds));

            if ($emptyIds) {
                $this->push(resolve(Queue::class), new DeleteEmptyDiscussionsJob($emptyIds, $this->erasureRequest?->processed_by));
            }
        } catch (Throwable $e) {
            // The erasure is already committed, so it must not be reported as failed.
            resolve(LoggerInterface::class)->error(
                sprintf('Could not update all discussions after erasing user #%d: %s', $this->user->id, $e->getMessage()),
                ['exception' => $e, 'discussion_ids' => $discussionIds]
            );
        }
    }

    protected function push(Queue $queue, AbstractJob $job, ?string $on = null): void
    {
        $queue->pushOn($on, $job);
    }

    /**
     * @param int[] $discussionIds
     */
    protected function updateSearchIndex(array $discussionIds): void
    {
        $indexers = resolve(SearchManager::class)->indexers(Discussion::class);

        if (! $indexers) {
            return;
        }

        foreach (array_chunk($discussionIds, 100) as $ids) {
            $discussions = Discussion::query()->whereKey($ids)->get()->all();

            foreach ($indexers as $indexer) {
                $this->push(
                    resolve(Queue::class),
                    new IndexJob($indexer, $discussions, IndexJob::SAVE),
                    property_exists($indexer, 'queue') ? $indexer::$queue : null
                );
            }
        }
    }
}
