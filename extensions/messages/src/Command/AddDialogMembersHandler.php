<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Messages\Command;

use Carbon\Carbon;
use Flarum\Foundation\ValidationException;
use Flarum\Group\Group;
use Flarum\Locale\Translator;
use Flarum\Messages\Access\MessagingPermission;
use Flarum\Messages\Dialog;
use Flarum\Messages\Dialog\Event\MembersAdded;
use Flarum\Messages\DialogEventMessages;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\NewRecipients;
use Flarum\Messages\RecipientLimit;
use Flarum\Messages\UserDialogState;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;

/**
 * Brings people and recipient Groups into a group, as if they had been among
 * its recipients from the start: they see all of it. Each person is checked
 * as a new recipient would be. Those already in it are left as they are.
 */
class AddDialogMembersHandler
{
    public function __construct(
        protected Dispatcher $events,
        protected ConnectionInterface $db,
        protected DialogEventMessages $eventMessages,
        protected NewRecipients $newRecipients,
        protected RecipientLimit $recipientLimit,
        protected Translator $translator,
    ) {
    }

    public function handle(AddDialogMembers $command): Dialog
    {
        $actor = $command->actor;

        /** @var Dialog $dialog */
        $dialog = Dialog::whereVisibleTo($actor)->findOrFail($command->dialogId);

        $actor->assertCan('addMembers', $dialog);

        $users = NewRecipients::ids($command->data['users'] ?? []);

        if ($users === null || (! $users && empty($command->data['groups']))) {
            throw new ValidationException([
                'users' => str_replace(':attribute', 'users', $this->translator->trans('validation.exists')),
            ]);
        }

        // Someone reading along through a recipient Group would otherwise make
        // themselves a member in their own right, and stay when it goes.
        if (in_array($actor->id, $users, true)) {
            throw new ValidationException([
                'users' => $this->translator->trans('flarum-messages.lib.add_yourself_message'),
            ]);
        }

        [$notices, $users, $groups] = $this->db->transaction(function () use ($dialog, $actor, $users, $command): array {
            // Locked: two people adding at once would each count the members
            // without the other's, and together pass the limit. Checked again
            // once locked: the actor may have been taken out meanwhile.
            Dialog::query()->whereKey($dialog->id)->lockForUpdate()->first();
            $dialog->refresh();
            $actor->assertCan('addMembers', $dialog);

            // A hidden Group it has is, to someone who can't see it, one it doesn't.
            $attached = $dialog->groups()->pluck('groups.id')->map(fn ($id) => (int) $id)->all();
            $visible = Group::whereVisibleTo($actor)->whereIn('id', $attached)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $groups = $this->newRecipients->groupIds($actor, $command->data['groups'] ?? [], $visible, count($attached));

            $members = $dialog->users()->pluck('users.id')->map(fn ($id) => (int) $id)->all();
            $users = array_values(array_diff($users, $members));

            // As for a new conversation: everyone in it but one is a recipient.
            if (count($members) + count($users) - 1 > ($limit = $this->recipientLimit->get())) {
                throw new ValidationException([
                    'users' => $this->translator->trans('flarum-messages.lib.too_many_recipients_message', ['count' => $limit]),
                ]);
            }

            if (User::whereVisibleTo($actor)->whereIn('id', $users)->count() !== count($users)) {
                throw new ValidationException([
                    'users' => str_replace(':attribute', 'users', $this->translator->trans('validation.exists')),
                ]);
            }

            $this->newRecipients->assertCanBeMessaged($actor, $users, group: true);

            // Those who left, or read along through a recipient Group, have a
            // row already: what they had read stays read.
            $states = UserDialogState::query()->where('dialog_id', $dialog->id)->whereIn('user_id', $users)->get();
            $returning = $states->pluck('user_id')->map(fn ($id) => (int) $id)->all();

            // Someone who left, or was taken out, isn't brought straight back by
            // whoever they left behind.
            if ($states->contains(fn (UserDialogState $state) => $state->left_at !== null) && ! MessagingPermission::canRemoveMembersFrom($actor, $dialog)) {
                throw new ValidationException([
                    'users' => $this->translator->trans('flarum-messages.lib.cannot_bring_back_message'),
                ]);
            }

            // Emailed about the next message, though older ones are unread:
            // SendMessageNotificationsJob counts 0 as never emailed.
            UserDialogState::query()->where('dialog_id', $dialog->id)->whereIn('user_id', $returning)
                ->update(['is_recipient' => true, 'left_at' => null, 'last_notified_message_id' => 0]);

            UserDialogState::query()->insert(array_map(
                fn (int $userId) => ['dialog_id' => $dialog->id, 'user_id' => $userId, 'joined_at' => Carbon::now(), 'is_recipient' => true, 'last_notified_message_id' => 0],
                array_values(array_diff($users, $returning))
            ));

            $dialog->groups()->attach($groups);

            $notices = [];

            if ($users) {
                $notices[] = $this->eventMessages->post($dialog, $actor, DialogMessage::USERS_ADDED, ['users' => $users]);
            }

            if ($groups) {
                $notices[] = $this->eventMessages->post($dialog, $actor, DialogMessage::GROUPS_ADDED, ['groups' => $groups]);
            }

            return [$notices, $users, $groups];
        });

        foreach ($notices as $notice) {
            $this->events->dispatch(new DialogMessage\Event\Created($notice));
        }

        if ($users || $groups) {
            $this->events->dispatch(new MembersAdded($dialog, $actor, $users, $groups));
        }

        return $dialog;
    }
}
