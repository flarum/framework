<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Notification;

use Carbon\Carbon;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;

class NotificationRepository
{
    /**
     * @return Collection<int, Notification>
     */
    public function findByUser(User $user, ?int $limit = null, int $offset = 0): Collection
    {
        return $this->query($user, $limit, $offset)->get();
    }

    /**
     * @return Builder<Notification>
     */
    public function query(User $user, ?int $limit = null, int $offset = 0): Builder
    {
        $primaries = Notification::query()
            ->selectRaw('MAX(id) AS id')
            ->selectRaw('COUNT(read_at IS NULL) AS unread_count')
            ->where('user_id', $user->id)
            ->whereIn('type', $user->getAlertableNotificationTypes())
            ->where('is_deleted', false)
            ->whereSubjectVisibleTo($user)
            ->groupBy('type', 'subject_id')
            ->orderByRaw('MAX(created_at) DESC')
            ->when($limit, fn (Builder $query) => $query->skip($offset)->take($limit));

        return Notification::query()
            ->select('notifications.*', 'p.unread_count')
            ->joinSub($primaries, 'p', 'notifications.id', '=', 'p.id')
            ->latest();
    }

    /**
     * The rows query() groups into, before the user's visibility of their
     * subjects is checked: the newest notification by id about each subject.
     *
     * @internal
     * @return Builder<Notification>
     */
    public function latestPerSubject(User $user): Builder
    {
        return Notification::query()
            ->select('notifications.*')
            ->where('notifications.user_id', $user->id)
            ->whereIn('notifications.type', $user->getAlertableNotificationTypes())
            ->where('notifications.is_deleted', false)
            ->where('notifications.id', '=', function (QueryBuilder $query): void {
                // MySQL only takes the first row from the index, rather than sort the
                // whole group for every row, when ordered by all of the index's columns.
                $query->select('newest.id')
                    ->from('notifications as newest')
                    ->whereColumn('newest.user_id', 'notifications.user_id')
                    ->whereColumn('newest.type', 'notifications.type')
                    ->whereColumn('newest.subject_id', 'notifications.subject_id')
                    ->where('newest.is_deleted', false)
                    ->orderByDesc('newest.user_id')
                    ->orderByDesc('newest.type')
                    ->orderByDesc('newest.subject_id')
                    ->orderByDesc('newest.id')
                    ->limit(1);
            })
            ->latest('notifications.created_at');
    }

    /**
     * Add the `unread_count` query() gives each row to a query that selects them.
     *
     * @internal
     * @param Builder<Notification> $query
     * @return Builder<Notification>
     */
    public function withUnreadCount(Builder $query): Builder
    {
        // Counts every row in the group, read or not, as query() always has.
        return $query->selectSub(function (QueryBuilder $query): void {
            $query->selectRaw('COUNT(read_at IS NULL)')
                ->from('notifications as grouped')
                ->whereColumn('grouped.user_id', 'notifications.user_id')
                ->whereColumn('grouped.type', 'notifications.type')
                ->whereColumn('grouped.subject_id', 'notifications.subject_id')
                ->where('grouped.is_deleted', false);
        }, 'unread_count');
    }

    public function markAllAsRead(User $user): void
    {
        Notification::query()
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => Carbon::now()]);
    }

    public function deleteAll(User $user): void
    {
        Notification::query()->where('user_id', $user->id)->delete();
    }
}
