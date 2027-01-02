<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages;

use Flarum\Group\Group;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;

class RecipientGroups
{
    public const SETTING = 'flarum-messages.recipient_groups';
    public const PERMISSION = 'dialog.messageGroups';
    public const LIMIT = 10;

    public function __construct(protected SettingsRepositoryInterface $settings)
    {
    }

    public function ids(): array
    {
        $ids = json_decode($this->settings->get(self::SETTING, '[]'), true);

        return is_array($ids) ? array_values(array_diff(array_map('intval', $ids), [Group::GUEST_ID, Group::MEMBER_ID])) : [];
    }

    public function canAddress(User $actor, Group $group): bool
    {
        return $actor->can('sendAnyMessage') && $actor->hasPermission(self::PERMISSION)
            && in_array($group->id, $this->ids(), true)
            && (! $group->is_hidden || $actor->can('viewHiddenGroups'));
    }

    /**
     * Those of the Groups the actor may address. Hidden ones are left out like
     * missing ones, so neither a refusal nor being throttled reveals them.
     *
     * @param int[] $groupIds
     * @return int[]
     */
    public function addressable(User $actor, array $groupIds): array
    {
        $groupIds = array_intersect(array_unique($groupIds), $this->ids());

        if (! $groupIds) {
            return [];
        }

        return Group::whereVisibleTo($actor)->whereIn('id', $groupIds)->get()
            ->filter(fn (Group $group): bool => $this->canAddress($actor, $group))
            ->map(fn (Group $group) => $group->id)
            ->values()
            ->all();
    }

    /**
     * How many members the Groups the actor may address have, besides the actor.
     *
     * @param int[] $groupIds
     */
    public function countMembers(array $groupIds, User $actor): int
    {
        $groupIds = $this->addressable($actor, $groupIds);

        if (! $groupIds) {
            return 0;
        }

        return (int) UserDialogState::query()->getConnection()->table('group_user')
            ->whereIn('group_id', $groupIds)
            ->where('user_id', '!=', $actor->id)
            ->distinct()
            ->count('user_id');
    }
}
