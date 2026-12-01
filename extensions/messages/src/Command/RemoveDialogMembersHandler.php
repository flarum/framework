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
use Flarum\Messages\Dialog;
use Flarum\Messages\Dialog\Event\MembersRemoved;
use Flarum\Messages\DialogEventMessages;
use Flarum\Messages\DialogMessage;
use Flarum\Messages\NewRecipients;
use Flarum\Messages\UserDialogState;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;

/**
 * Takes people and recipient Groups out of a group. Someone taken out is out
 * as if they had left, even while a recipient Group they are in stays; what
 * they wrote stays for the others.
 */
class RemoveDialogMembersHandler
{
    public function __construct(
        protected Dispatcher $events,
        protected ConnectionInterface $db,
        protected DialogEventMessages $eventMessages,
        protected Translator $translator,
    ) {
    }

    public function handle(RemoveDialogMembers $command): Dialog
    {
        $actor = $command->actor;

        /** @var Dialog $dialog */
        $dialog = Dialog::whereVisibleTo($actor)->findOrFail($command->dialogId);

        $actor->assertCan('removeMembers', $dialog);

        $users = NewRecipients::ids($command->data['users'] ?? []);
        $groups = NewRecipients::ids($command->data['groups'] ?? []);

        if ($users === null || $groups === null || (! $users && ! $groups)) {
            throw new ValidationException([
                ($groups === null && $users !== null ? 'groups' : 'users') => $this->translator->trans('flarum-messages.lib.not_members_message'),
            ]);
        }

        // Leaving is how members take themselves out.
        if (in_array($actor->id, $users, true)) {
            throw new ValidationException([
                'users' => $this->translator->trans('flarum-messages.lib.remove_yourself_message'),
            ]);
        }

        $notices = $this->db->transaction(function () use ($dialog, $actor, $users, $groups): array {
            Dialog::query()->whereKey($dialog->id)->lockForUpdate()->first();
            $dialog->refresh();
            $actor->assertCan('removeMembers', $dialog);

            if (array_diff($users, $dialog->users()->pluck('users.id')->map(fn ($id) => (int) $id)->all())) {
                throw new ValidationException(['users' => $this->translator->trans('flarum-messages.lib.not_members_message')]);
            }

            // Only Groups the actor may see: a hidden one isn't theirs to find or take out.
            $visible = Group::whereVisibleTo($actor)->whereIn('id', $dialog->groups()->pluck('groups.id'))->pluck('id')->map(fn ($id) => (int) $id)->all();

            if (array_diff($groups, $visible)) {
                throw new ValidationException(['groups' => $this->translator->trans('flarum-messages.lib.not_members_message')]);
            }

            UserDialogState::query()->where('dialog_id', $dialog->id)->whereIn('user_id', $users)
                ->update(['is_recipient' => false, 'left_at' => Carbon::now()]);

            $dialog->groups()->detach($groups);

            $notices = [];

            if ($users) {
                $notices[] = $this->eventMessages->post($dialog, $actor, DialogMessage::USERS_REMOVED, ['users' => $users]);
            }

            if ($groups) {
                $notices[] = $this->eventMessages->post($dialog, $actor, DialogMessage::GROUPS_REMOVED, ['groups' => $groups]);
            }

            return $notices;
        });

        foreach ($notices as $notice) {
            $this->events->dispatch(new DialogMessage\Event\Created($notice));
        }

        $this->events->dispatch(new MembersRemoved($dialog, $actor, $users, $groups));

        return $dialog;
    }
}
