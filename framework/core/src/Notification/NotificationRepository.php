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
     * The newest unread notification about each subject, or the newest one if
     * they are all read.
     *
     * @return Builder<Notification>
     */
    public function query(User $user, ?int $limit = null, int $offset = 0): Builder
    {
        $primaries = Notification::query()
            ->selectRaw('COALESCE(MAX(CASE WHEN read_at IS NULL THEN id END), MAX(id)) AS id')
            ->selectRaw('COUNT(read_at IS NULL) AS unread_count')
            ->where('user_id', $user->id)
            ->whereIn('type', $user->getAlertableNotificationTypes())
            ->where('is_deleted', false)
            ->whereSubjectVisibleTo($user)
            ->groupBy('type', 'subject_id')
            ->orderByRaw('COALESCE(MAX(CASE WHEN read_at IS NULL THEN created_at END), MAX(created_at)) DESC')
            ->when($limit, fn (Builder $query) => $query->skip($offset)->take($limit));

        return Notification::query()
            ->select('notifications.*', 'p.unread_count')
            ->joinSub($primaries, 'p', 'notifications.id', '=', 'p.id')
            ->latest();
    }

    /**
     * The rows query() groups into, before the user's visibility of their
     * subjects is checked: the newest unread notification by id about each
     * subject, or the newest one if they are all read.
     *
     * @internal
     * @return Builder<Notification>
     */
    public function latestPerSubject(User $user): Builder
    {
        $sameSubject = fn (QueryBuilder $query): QueryBuilder => $query
            ->selectRaw('1')
            ->from('notifications as other')
            ->whereColumn('other.user_id', 'notifications.user_id')
            ->whereColumn('other.type', 'notifications.type')
            ->whereColumn('other.subject_id', 'notifications.subject_id')
            ->where('other.is_deleted', false);

        return Notification::query()
            ->select('notifications.*')
            ->where('notifications.user_id', $user->id)
            ->whereIn('notifications.type', $user->getAlertableNotificationTypes())
            ->where('notifications.is_deleted', false)
            ->whereNotExists(fn (QueryBuilder $query) => $sameSubject($query)
                ->whereColumn('other.id', '>', 'notifications.id')
                ->where(fn (QueryBuilder $query) => $query
                    ->whereNull('other.read_at')
                    ->orWhereNotNull('notifications.read_at')))
            ->whereNotExists(fn (QueryBuilder $query) => $sameSubject($query)
                ->whereNotNull('notifications.read_at')
                ->whereNull('other.read_at'))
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
