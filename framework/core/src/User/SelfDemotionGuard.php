<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\User;

use Flarum\Group\Group;
use Flarum\User\Event\Saving;
use Flarum\User\Exception\PermissionDeniedException;

class SelfDemotionGuard
{
    /**
     * Prevent an admin from removing their admin permission via the API.
     *
     * @throws PermissionDeniedException
     */
    public function handle(Saving $event): void
    {
        // Non-admin users pose no problem
        if (! $event->actor->isAdmin()) {
            return;
        }

        // Only admins can demote users, which means demoting other users is
        // fine, because we still have at least one admin (the actor) left
        if ($event->actor->id !== $event->user->id) {
            return;
        }

        // Not Arr::get(): a key with dots in it would win over the groups that
        // are saved.
        $relationship = $event->data['relationships']['groups'] ?? null;

        // Without it, the groups were not changed (and thus not removed) - we're fine!
        if (! isset($relationship)) {
            return;
        }

        // Null data is saved as no groups.
        $groups = $relationship['data'] ?? [];

        $adminGroups = array_filter($groups, function (array $group): bool {
            return $group['id'] == Group::ADMINISTRATOR_ID;
        });

        // As long as the user is still part of the admin group, all is good
        if ($adminGroups !== []) {
            return;
        }

        // If we get to this point, we have to prohibit the edit
        throw new PermissionDeniedException;
    }
}
