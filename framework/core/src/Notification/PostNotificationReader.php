<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Notification;

use Carbon\Carbon;
use Closure;
use DateTimeInterface;
use Flarum\Discussion\UserState;
use Flarum\Notification\Blueprint\AboutPostInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Event\ReadWithPosts;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Marks notifications about posts as read along with the posts.
 *
 * @see AboutPostInterface
 */
class PostNotificationReader
{
    protected const CHUNK_SIZE = 1000;

    public function __construct(
        protected Container $container,
        protected Dispatcher $events
    ) {
    }

    /**
     * Read the notifications about every post up to the user's saved read
     * position in the discussions.
     *
     * @param int[] $discussionIds
     */
    public function readDiscussions(User $actor, array $discussionIds): void
    {
        $this->read($actor, $this->aboutReadPosts($actor, $discussionIds));
    }

    /**
     * Read the notifications about the posts the user read since an earlier
     * position, and those left unread about posts read by then.
     *
     * One that came later, about a post they had already read, stays unread:
     * nothing tells whether they have gone back to that post.
     */
    public function readSince(User $actor, int $discussionId, int $number, ?DateTimeInterface $readAt): void
    {
        $this->read($actor, $this->aboutReadPosts($actor, [$discussionId], $this->since($number, $readAt)));
    }

    /**
     * Whether saving the user's read position again would read notifications.
     */
    public function hasUnread(User $actor, UserState $state): bool
    {
        return $this->aboutReadPosts(
            $actor,
            [$state->discussion_id],
            $this->since((int) $state->last_read_post_number, $state->last_read_at)
        ) !== [];
    }

    /**
     * Read every notification about a post from before the user last marked all
     * discussions as read.
     */
    public function readAll(User $actor): void
    {
        $this->read($actor, $this->ids(
            $this->unread($actor)
                ->whereIn('type', array_keys($this->types()))
                ->where('created_at', '<=', $actor->marked_all_as_read_at)
                ->whereSubjectVisibleTo($actor)
        ));
    }

    /**
     * Read the notifications of the recipients who read the post after the
     * action that caused them, while they waited in the queue.
     *
     * Anyone who read that far before the action keeps theirs: it may be about
     * a mention edited into the post, or a post that was only now approved.
     *
     * @param User[] $recipients
     */
    public function readOnArrival(BlueprintInterface $blueprint, array $recipients, DateTimeInterface $causedAt): void
    {
        if (! $blueprint instanceof AboutPostInterface) {
            return;
        }

        // Times are whole seconds. A post created in the same one can't have
        // been read before the action, but an older one can.
        $sinceAction = fn (string $column): Closure => fn (QueryBuilder $query) => $query
            ->where($column, '>', $causedAt)
            ->orWhere(fn (QueryBuilder $query) => $query
                ->where($column, $causedAt)
                ->where('posts.created_at', '>=', $causedAt));

        $rows = Notification::matchingBlueprint($blueprint)
            ->whereIn('user_id', array_map(fn (User $user) => $user->id, $recipients))
            ->whereNull('read_at')
            ->whereExists(fn (QueryBuilder $posts) => $this->matchingPost($posts, $blueprint::class)
                // Hidden while the job waited, so not seen on the way past it.
                ->whereNull('posts.hidden_at')
                ->where(fn (QueryBuilder $posts) => $posts
                    ->whereExists(fn (QueryBuilder $query) => $this->readPosition($query)->where($sinceAction('discussion_user.last_read_at')))
                    ->orWhereExists(fn (QueryBuilder $query) => $query
                        ->selectRaw('1')
                        ->from('users')
                        ->whereColumn('users.id', 'notifications.user_id')
                        ->where($sinceAction('users.marked_all_as_read_at')))))
            ->toBase()
            ->get(['id', 'user_id']);

        if ($rows->isEmpty()) {
            return;
        }

        $this->markAsRead($rows->pluck('id')->all(), Carbon::now());

        Notification::forgetCachedCounts($rows->pluck('user_id')->all());
    }

    /**
     * @param int[] $ids
     */
    protected function read(User $actor, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $now = Carbon::now();

        $this->markAsRead($ids, $now);

        Notification::forgetCachedCounts([$actor->id]);

        $this->events->dispatch(new ReadWithPosts($actor, $ids, $now));
    }

    /**
     * @return Builder<Notification>
     */
    protected function unread(User $actor): Builder
    {
        return Notification::query()
            ->where('user_id', $actor->id)
            ->where('is_deleted', false)
            ->whereNull('read_at');
    }

    /**
     * Selected before updating: MySQL would lock the posts it looks up.
     *
     * @param Builder<Notification> $query
     * @return int[]
     */
    protected function ids(Builder $query): array
    {
        return $query->toBase()->pluck('id')->map(intval(...))->all();
    }

    /**
     * @param int[] $ids
     */
    protected function markAsRead(array $ids, Carbon $now): void
    {
        foreach (array_chunk($ids, static::CHUNK_SIZE) as $chunk) {
            Notification::query()->whereIn('id', $chunk)->update(['read_at' => $now]);
        }
    }

    /**
     * The unread notifications about posts the user can see and has read in the
     * discussions.
     *
     * @param int[] $discussionIds
     * @param (Closure(QueryBuilder): mixed)|null $constraint
     * @return int[]
     */
    protected function aboutReadPosts(User $actor, array $discussionIds, ?Closure $constraint = null): array
    {
        if ($this->types() === []) {
            return [];
        }

        $matching = fn (bool $visible): Closure => function (Builder $query) use ($actor, $discussionIds, $constraint, $visible): void {
            foreach ($this->types() as $type => $blueprint) {
                $query->orWhere(fn (Builder $query) => $query
                    ->where('type', $type)
                    ->whereExists(function (QueryBuilder $posts) use ($blueprint, $actor, $discussionIds, $constraint, $visible): void {
                        $this->matchingPost($posts, $blueprint);

                        if ($visible) {
                            Post::query()->setQuery($posts)->whereVisibleTo($actor);

                            return;
                        }

                        $posts->whereIn('posts.discussion_id', $discussionIds)
                            ->whereExists(fn (QueryBuilder $query) => $this->readPosition($query));

                        if ($constraint) {
                            $posts->where($constraint);
                        }
                    }));
            }
        };

        // Most are about other discussions, so checking what the user can see,
        // which costs far more, is left to the few that aren't.
        $ids = $this->ids($this->unread($actor)->where($matching(false)));

        return $ids === [] ? [] : $this->ids(
            Notification::query()
                ->whereIntegerInRaw('id', $ids)
                ->whereSubjectVisibleTo($actor)
                ->where($matching(true))
        );
    }

    /**
     * @return Closure(QueryBuilder): mixed
     */
    protected function since(int $number, ?DateTimeInterface $readAt): Closure
    {
        return fn (QueryBuilder $posts) => $posts
            ->where('posts.number', '>', $number)
            ->when($readAt, fn (QueryBuilder $posts) => $posts->orWhere('notifications.created_at', '<=', $readAt));
    }

    /**
     * @param class-string<AboutPostInterface> $blueprint
     */
    protected function matchingPost(QueryBuilder $posts, string $blueprint): QueryBuilder
    {
        return $posts
            ->selectRaw('1')
            ->from('posts')
            ->where(function (QueryBuilder $posts) use ($blueprint): void {
                $blueprint::matchPost($posts);
            });
    }

    /**
     * The read position that covers the post, of the user being notified.
     */
    protected function readPosition(QueryBuilder $query): QueryBuilder
    {
        return $query
            ->selectRaw('1')
            ->from('discussion_user')
            ->whereColumn('discussion_user.discussion_id', 'posts.discussion_id')
            ->whereColumn('discussion_user.user_id', 'notifications.user_id')
            ->whereColumn('discussion_user.last_read_post_number', '>=', 'posts.number');
    }

    /**
     * @return array<string, class-string<AboutPostInterface>>
     */
    protected function types(): array
    {
        $types = [];

        foreach (array_keys($this->container->make('flarum.notification.blueprints')) as $blueprint) {
            if (is_subclass_of($blueprint, AboutPostInterface::class)) {
                $types[$blueprint::getType()] = $blueprint;
            }
        }

        return $types;
    }
}
