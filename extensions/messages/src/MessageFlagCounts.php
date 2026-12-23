<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages;

use Carbon\Carbon;
use Flarum\Group\Group;
use Flarum\Messages\DialogMessageFlag\Event\Created;
use Flarum\Messages\DialogMessageFlag\Event\Dismissed;
use Flarum\User\User;

/** How many reported messages a moderator has to look at, as flarum/flags counts flagged posts. */
class MessageFlagCounts
{
    public static function total(User $actor): int
    {
        return DialogMessageFlag::whereVisibleTo($actor)->distinct()->count('dialog_message_flags.dialog_message_id');
    }

    /** Reported since they last opened the list, which flarum/flags' own list also marks. */
    public static function new(User $actor): int
    {
        $query = DialogMessageFlag::whereVisibleTo($actor);

        if ($time = $actor->read_flags_at) {
            $query->where('dialog_message_flags.created_at', '>', $time);
        }

        return $query->distinct()->count('dialog_message_flags.dialog_message_id');
    }

    /**
     * With flarum/realtime: each reader's counts, when a message is reported or
     * its reports are dismissed. Readers see every report, so the counts come
     * from one query whoever reads them.
     *
     * @return array<int, array<string, int>>
     */
    public static function signals(Created|Dismissed $event): array
    {
        $groupIds = Group::query()
            ->whereHas('permissions', fn ($query) => $query->where('permission', DialogMessageFlag::VIEW_PERMISSION))
            ->pluck('id')
            ->push(Group::ADMINISTRATOR_ID);

        $readers = User::query()
            ->whereHas('groups', fn ($query) => $query->whereIn('groups.id', $groupIds))
            ->with('groups')
            ->get()
            ->filter(fn (User $user): bool => $user->hasPermission(DialogMessageFlag::VIEW_PERMISSION));

        if ($readers->isEmpty()) {
            return [];
        }

        $lastReported = DialogMessageFlag::query()
            ->groupBy('dialog_message_id')
            ->selectRaw('max(created_at) as last_reported')
            ->pluck('last_reported')
            ->map(fn ($time) => Carbon::parse($time));

        return $readers->mapWithKeys(fn (User $user): array => [$user->id => [
            'messageFlagCount' => $lastReported->count(),
            'newMessageFlagCount' => $user->read_flags_at
                ? $lastReported->filter(fn (Carbon $time) => $time->gt($user->read_flags_at))->count()
                : $lastReported->count(),
        ]])->all();
    }
}
