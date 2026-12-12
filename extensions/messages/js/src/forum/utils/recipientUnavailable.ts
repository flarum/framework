import app from 'flarum/forum/app';
import type Mithril from 'mithril';
import type User from 'flarum/common/models/User';

/** The server still has the final say. */
export default function recipientUnavailable(user: User): Mithril.Children {
  if (user.attribute<boolean>('refusesNewMessages')) {
    return app.translator.trans('flarum-messages.forum.recipient_selection_modal.refuses_new_messages_text');
  }

  if (app.session.user!.canMessageUsersWithoutPermission() || user.canSendAnyMessage() !== false) {
    return null;
  }

  return app.translator.trans('flarum-messages.forum.recipient_selection_modal.cannot_reply_text');
}
