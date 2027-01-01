import app from 'flarum/forum/app';
import Notification from 'flarum/forum/components/Notification';

import { isPermanentSuspensionDate } from '../helpers/suspensionHelper';

export default class UserSuspendedNotification extends Notification {
  icon() {
    return 'fas fa-ban';
  }

  href() {
    return app.route.user(this.attrs.notification.subject());
  }

  content() {
    const content = this.attrs.notification.content() ?? {};
    const { suspendedUntil, suspendedAt } = content;

    // Before Flarum 2.1.3, a single date was stored: the end of the suspension in
    // 1.x, its start in 2.x. Only an indefinite end is certain not to be a start.
    if (isPermanentSuspensionDate(suspendedUntil ?? content[0])) {
      return app.translator.trans('flarum-suspend.forum.notifications.user_suspended_indefinite_text');
    }

    // Editing the reason of an expired suspension notifies too.
    if (!suspendedUntil || suspendedUntil <= suspendedAt) {
      return app.translator.trans('flarum-suspend.forum.notifications.user_suspended_unknown_length_text');
    }

    return app.translator.trans('flarum-suspend.forum.notifications.user_suspended_text', {
      timeReadable: dayjs(suspendedUntil).from(suspendedAt, true),
    });
  }

  excerpt() {
    return null;
  }
}
