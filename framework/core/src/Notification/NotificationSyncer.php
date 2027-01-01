<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Notification;

use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Driver\NotificationDriverInterface;
use Flarum\User\User;

/**
 * The Notification Syncer commits notification blueprints to the database, and
 * sends them via email depending on user preference. Where a blueprint
 * represents a single notification, the syncer associates it with a particular
 * user(s) and makes it available in their inbox.
 */
class NotificationSyncer
{
    /**
     * A map of notification drivers.
     *
     * @var NotificationDriverInterface[]
     */
    protected static array $notificationDrivers = [];

    /**
     * @var callable[]
     */
    protected static array $beforeSendingCallbacks = [];

    /**
     * Sync a notification so that it is visible to the specified users, and not
     * visible to anyone else. If it is being made visible for the first time,
     * attempt to send the user an email.
     *
     * @param User[] $users
     */
    public function sync(BlueprintInterface $blueprint, array $users): void
    {
        // Find all existing notification records in the database matching this
        // blueprint. We will begin by assuming that they all need to be
        // deleted in order to match the provided list of users.
        $toDelete = Notification::matchingBlueprint($blueprint)->get();
        $toUndelete = [];
        $toRestore = [];
        $newRecipients = [];

        // For each of the provided users, check to see if they already have
        // a notification record in the database. If they do, we will make sure
        // it isn't marked as deleted. If they don't, we will want to create a
        // new record for them.
        foreach ($users as $user) {
            /** @var Notification|null $existing */
            $existing = $toDelete->first(function (Notification $notification) use ($user): bool {
                return $notification->user_id === $user->id;
            });

            if ($existing) {
                $toUndelete[] = $existing->id;

                if ($existing->is_deleted) {
                    $toRestore[] = $existing->user_id;
                }

                $toDelete->forget($toDelete->search($existing));
            } else {
                $newRecipients[] = $user;
            }
        }

        // Delete all the remaining notification records which weren't
        // removed from this collection by the above loop. Un-delete the
        // existing records that we want to keep.
        if (count($toDelete)) {
            $this->setDeleted($toDelete->pluck('id')->all(), true);
        }

        if (count($toUndelete)) {
            $this->setDeleted($toUndelete, false);
        }

        // Withdrawing or restoring a notification changes its recipient's
        // unread and new counts, which are cached.
        Notification::forgetCachedCounts(array_merge(
            $toDelete->where('is_deleted', false)->pluck('user_id')->all(),
            $toRestore,
        ));

        $newRecipients = static::filterRecipients($blueprint, $newRecipients);

        // Create a notification record, and send an email, for all users
        // receiving this notification for the first time (we know because they
        // didn't have a record in the database), unless the notification scope
        // has already notified them. As both operations can be intensive on
        // resources (database and mail server), we queue them.
        foreach (static::getNotificationDrivers() as $channel => $driver) {
            $driver->send($blueprint, $this->limitToScope($blueprint, $channel, $newRecipients));
        }
    }

    /**
     * Only users who turned the channel on for this type claim it, so a type
     * they muted can't take the place of one they want.
     *
     * @param User[] $users
     * @return User[]
     */
    protected function limitToScope(BlueprintInterface $blueprint, string $channel, array $users): array
    {
        $scope = NotificationScope::current();

        if ($scope === null || $users === []) {
            return $users;
        }

        $key = User::getNotificationPreferenceKey($blueprint::getType(), $channel);
        $claiming = [];
        $others = [];

        foreach ($users as $user) {
            if ($user->getPreference($key)) {
                $claiming[$user->id] = $user;
            } else {
                $others[] = $user;
            }
        }

        if ($claiming === []) {
            return $users;
        }

        $won = resolve(NotificationScope::class)->claim($scope, $channel, $blueprint, array_keys($claiming));

        return array_merge($others, array_values(array_intersect_key($claiming, array_flip($won))));
    }

    /**
     * Delete a notification for all users.
     */
    public function delete(BlueprintInterface $blueprint): void
    {
        $this->setDeletedMatching($blueprint, true);
    }

    /**
     * Restore a notification for all users.
     */
    public function restore(BlueprintInterface $blueprint): void
    {
        $this->setDeletedMatching($blueprint, false);
    }

    /**
     * Set the deleted status of every notification record matching the
     * blueprint, and forget the cached counts of the users whose records
     * changed.
     */
    protected function setDeletedMatching(BlueprintInterface $blueprint, bool $isDeleted): void
    {
        $rows = Notification::matchingBlueprint($blueprint)
            ->where('is_deleted', ! $isDeleted)
            ->toBase()
            ->get(['id', 'user_id']);

        if ($rows->isEmpty()) {
            return;
        }

        $this->setDeleted($rows->pluck('id')->all(), $isDeleted);

        Notification::forgetCachedCounts($rows->pluck('user_id')->all());
    }

    /**
     * Limit notifications to one per user for the entire duration of the given
     * callback, including those sent from jobs it queues.
     *
     * @deprecated Use NotificationScope::run().
     */
    public function onePerUser(callable $callback): void
    {
        // Callers inside an action, such as a Posted listener, belong to its scope.
        if (NotificationScope::current() !== null) {
            $callback();

            return;
        }

        NotificationScope::run($callback);
    }

    /**
     * Set the deleted status of a list of notification records.
     *
     * @param int[] $ids
     */
    protected function setDeleted(array $ids, bool $isDeleted): void
    {
        Notification::query()->whereIn('id', $ids)->update(['is_deleted' => $isDeleted]);
    }

    /**
     * @internal
     */
    public static function addNotificationDriver(string $driverName, NotificationDriverInterface $driver): void
    {
        static::$notificationDrivers[$driverName] = $driver;
    }

    /**
     * @return NotificationDriverInterface[]
     */
    public static function getNotificationDrivers(): array
    {
        return static::$notificationDrivers;
    }

    /**
     * @internal
     */
    public static function beforeSending(callable $callback): void
    {
        static::$beforeSendingCallbacks[] = $callback;
    }

    /**
     * @internal
     *
     * @param User[] $recipients
     * @return User[]
     */
    public static function filterRecipients(BlueprintInterface $blueprint, array $recipients): array
    {
        foreach (static::$beforeSendingCallbacks as $callback) {
            $recipients = $callback($blueprint, $recipients);
        }

        return $recipients;
    }
}
