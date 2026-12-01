import app from 'flarum/forum/app';
import type Group from 'flarum/common/models/Group';
import type User from 'flarum/common/models/User';
import type Dialog from '../../common/models/Dialog';
import changeMembers from './changeMembers';
import recipientUnavailable from './recipientUnavailable';

export default function chooseMembersToAdd(dialog: Dialog, onchange?: () => void): void {
  const members = (dialog.users() || []).filter(Boolean) as User[];
  const existingGroups = (dialog.groups() || []).filter(Boolean) as Group[];
  let groups: Group[] = [];

  // Over the conversation's details, when opened from them.
  app.modal.show(
    () => import('../components/RecipientSelectionModal'),
    {
      title: app.translator.trans('flarum-messages.forum.add_members_modal.title', {}, true),
      selected: [],
      selectedGroups: [],
      excludedGroups: existingGroups,
      maxGroups: Math.max(0, 10 - existingGroups.length),
      onsubmitGroups: (chosen: Group[]) => (groups = chosen),
      // Everyone in it but one is a recipient; the server refuses more.
      maxItems: Math.max(1, (app.forum.attribute<number>('messagesMaxRecipients') || 1) - (members.length - 1)),
      excluded: (user: User) => user === app.session.user || members.includes(user) || user.canMessage() === false,
      unavailable: recipientUnavailable,
      onsubmit: (users: User[]) => {
        changeMembers(dialog, 'add', users, groups).then(
          () => {
            onchange?.();
            m.redraw();
          },
          () => {}
        );
      },
    },
    true
  );
}
