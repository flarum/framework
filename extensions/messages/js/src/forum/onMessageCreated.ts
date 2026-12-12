import app from 'flarum/forum/app';
import type Dialog from '../common/models/Dialog';
import type DialogMessage from '../common/models/DialogMessage';

const includeOf = (include?: string | string[]): string | undefined => (Array.isArray(include) ? include.join(',') : include);

const MEMBERSHIP_NOTICES = ['userLeft', 'usersAdded', 'usersRemoved', 'groupsAdded', 'groupsRemoved'];

/** The dropdown shows this many unread dialogs. */
const DROPDOWN_LIMIT = 5;

/**
 * Brings a new message into every list that shows its dialog, in place: the
 * payload carries the message and its dialog (with this member's unread
 * count), so only a dialog new to this browser, or whose participants
 * changed, needs fetching.
 */
export default function onMessageCreated(data: any): void {
  const dialogId: string | undefined = data?.data?.relationships?.dialog?.data?.id;

  if (!dialogId) return;

  const known = app.store.getById<Dialog>('dialogs', dialogId);
  const wasUnread = !!known?.unreadCount();
  const message = app.store.pushPayload<DialogMessage>(data) as DialogMessage;
  const fromSelf = message.user() === app.session.user;

  const show = (dialog: Dialog) => {
    // Two notices arrive at once for people and groups brought in together:
    // the fetch for the first may come back last.
    const current = dialog.lastMessage();
    if (!current || Number(current.id()) <= Number(message.id())) {
      dialog.pushData({ relationships: { lastMessage: { data: { type: 'dialog-messages', id: message.id()! } } } } as any);
    }

    app.dialogs.receive(dialog);
    // A notice, such as someone leaving, is nothing to read.
    if (!fromSelf && message.isComment()) app.dropdownDialogs.receive(dialog, DROPDOWN_LIMIT);

    // Brought into a conversation: what was said before is theirs to read.
    if (!known && broughtIn(message) && dialog.unreadCount()) {
      app.dropdownDialogs.receive(dialog, DROPDOWN_LIMIT);
      app.session.user!.pushAttributes({ unreadDialogCount: (app.session.user!.attribute<number>('unreadDialogCount') ?? 0) + 1 });
    }

    m.redraw();
  };

  // The count is of unread dialogs, so it moves only when this message is the
  // first unread one. That is read off the payload, which carries this
  // member's unread count after the message, rather than off the store:
  // another handler on the same channel (Deck's) may have put the payload in
  // the store first, and then the store already said the dialog was unread.
  const unreadAfter = (data.included ?? []).find((item: any) => item?.type === 'dialogs' && String(item.id) === String(dialogId))?.attributes
    ?.unreadCount;
  const becameUnread = typeof unreadAfter === 'number' ? unreadAfter === 1 : !wasUnread;

  if (!fromSelf && message.isComment() && becameUnread) {
    app.session.user!.pushAttributes({ unreadDialogCount: (app.session.user!.attribute<number>('unreadDialogCount') ?? 0) + 1 });
  }

  // A dialog this browser hasn't seen needs its participants for the list,
  // and one whose participants changed needs them again.
  if (known && known.users() && !MEMBERSHIP_NOTICES.includes(message.type() as string)) {
    show(known);
  } else {
    app.store
      // As the list asks for dialogs, so this one arrives with what the others have.
      .find<Dialog>('dialogs', dialogId, { include: includeOf(app.dialogs.requestParams().include) })
      .then(show)
      .catch(() => {});
  }
}

/** Whether the notice brought this member in, in person or with one of their groups. */
function broughtIn(message: DialogMessage): boolean {
  const data = message.eventData();
  const me = app.session.user!;

  if (message.type() === 'usersAdded') return (data.users || []).map(String).includes(me.id());
  if (message.type() === 'groupsAdded') return (me.groups() || []).some((group) => group && (data.groups || []).map(String).includes(group.id()));

  return false;
}
