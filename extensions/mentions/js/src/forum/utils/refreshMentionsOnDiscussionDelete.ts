import { extend } from 'flarum/common/extend';
import Discussion from 'flarum/common/models/Discussion';
import type User from 'flarum/common/models/User';
import app from 'flarum/forum/app';
import UserPage from 'flarum/forum/components/UserPage';
import revalidateMentionsPage from './revalidateMentionsPage';

export default function refreshMentionsOnDiscussionDelete(): void {
  // DELETE returns no recipients and the discussion may have unloaded posts.
  // Refresh cached profiles as they are visited, avoiding a request per user.
  const stale = new WeakSet<User>();

  function refresh(user: User): void {
    if (!stale.delete(user)) return;

    app.store.find<User>('users', user.id()!, {}, { errorHandler: () => {} }).catch(() => stale.add(user));
  }

  extend(UserPage.prototype, 'show', (_, user) => refresh(user));

  extend(Discussion.prototype, 'delete', function (result) {
    result.then(
      () => {
        app.store.all<User>('users').forEach((user) => stale.add(user));

        const current = app.current.get('user');
        if (current) refresh(current);
        revalidateMentionsPage(null);
      },
      () => {}
    );
  });
}
