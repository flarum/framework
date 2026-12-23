<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Access;

use Flarum\Messages\Dialog;
use Flarum\User\User;

/**
 * Who may send a message where.
 *
 * Members with `dialog.sendMessage` message each other. They can't message
 * someone without it, who couldn't reply, or start a group with them. Holders of
 * `dialog.messageUsersWithoutPermission` can, and once one of them has sent a
 * message in a dialog, everyone in it can reply. Nobody can message someone
 * another extension rules out (UserPolicy::message). Once a group exists,
 * though, its members' own standing doesn't stop the others writing in it.
 */
class MessagingPermission
{
    public const SEND = 'dialog.sendMessage';

    public const MESSAGE_USERS_WITHOUT_PERMISSION = 'dialog.messageUsersWithoutPermission';

    public const REMOVE_MEMBERS = 'dialog.removeMembers';

    public static function canReply(User $user): bool
    {
        return $user->hasPermission(self::SEND);
    }

    public static function canMessageUsersWithoutPermission(User $user): bool
    {
        return $user->hasPermission(self::MESSAGE_USERS_WITHOUT_PERMISSION);
    }

    /**
     * Whether the actor may send in a dialog they are a member of. Membership
     * itself is the caller's to check: anything serialised to the actor
     * already is one of their dialogs.
     */
    public static function canSendIn(User $actor, Dialog $dialog): bool
    {
        // In a group, a member who can't reply, or can't be written to at
        // all, still leaves others to talk to: they don't hold the group up.
        // The latter just aren't notified (SendMessageNotificationsJob). So
        // only the actor's own right to send counts, which needs no members.
        if ($dialog->isGroup()) {
            return $dialog->anyone_can_reply
                || self::canMessageUsersWithoutPermission($actor)
                || $actor->hasPermission(self::SEND);
        }

        // Never to a member nobody may write to, such as one anonymised by
        // flarum/gdpr, however open the dialog is.
        if ($dialog->directMembers->contains(fn (User $member): bool => ! $member->is($actor) && $actor->cannot('message', $member))) {
            return false;
        }

        if ($dialog->anyone_can_reply || self::canMessageUsersWithoutPermission($actor)) {
            return true;
        }

        if (! $actor->hasPermission(self::SEND)) {
            return false;
        }

        // Not to a member who can't reply, in a dialog nobody has opened up.
        return $dialog->directMembers->every(
            fn (User $member): bool => $member->is($actor) || self::canReply($member)
        );
    }

    /**
     * Whether the actor may bring people or recipient Groups into a group:
     * anyone who can write in it and start conversations, as bringing someone
     * in starts one for them. Membership is the caller's to check.
     */
    public static function canAddMembersTo(User $actor, Dialog $dialog): bool
    {
        return $dialog->isGroup() && $actor->can('sendAnyMessage') && self::canSendIn($actor, $dialog);
    }

    /**
     * Whether the actor may take others out of a group, or bring back those who
     * left or were taken out: whoever started it, while they may start
     * conversations, and those allowed to. Holding canSendIn() isn't enough: a
     * suspended starter has it where anyone can reply. Only holders of the
     * permission may take administrators out: see canRemoveAdministrators().
     * Membership is the caller's to check.
     */
    public static function canRemoveMembersFrom(User $actor, Dialog $dialog): bool
    {
        return $dialog->isGroup() && (
            ($dialog->user_id === $actor->id && $actor->can('sendAnyMessage'))
            || $actor->hasPermission(self::REMOVE_MEMBERS)
        );
    }

    /**
     * Starting the group isn't enough to take administrators out of it.
     */
    public static function canRemoveAdministrators(User $actor): bool
    {
        return $actor->hasPermission(self::REMOVE_MEMBERS);
    }
}
