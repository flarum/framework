import app from 'flarum/forum/app';
import type User from 'flarum/common/models/User';

import UserMentionCard from './components/UserMentionCard';

// The composer's previews are posts being edited.
const mentions = '.CommentPost:not(.editing) .Post-body .UserMention[data-id]';

const requested = new Set<string>();

function loadUser(id: string) {
  if (app.store.getById<User>('users', id)?.groups() || requested.has(id)) return;

  requested.add(id);

  app.store
    .find<User>('users', id, {}, { errorHandler: () => {} })
    .then(() => m.redraw())
    .catch(() => requested.delete(id));
}

export default function addUserMentionCards() {
  // Outside the post, where the card would trigger the hover card of the post's author.
  const container = document.createElement('div');
  document.body.append(container);

  let mention: HTMLElement | null = null;
  let timeout: number;

  const hide = () => {
    mention = null;
    m.mount(container, null);
  };

  const card = {
    view: () => {
      // The post may have been redrawn, or the page left, since the card was shown.
      const user = mention?.isConnected && app.store.getById<User>('users', mention.dataset.id!);

      // Without their groups, core's Edit User dialog would save them as having none.
      return user && user.groups() && <UserMentionCard user={user} mention={mention} onclose={hide} />;
    },
  };

  const show = (target: HTMLElement) => {
    mention = target;
    m.mount(container, card);
    loadUser(target.dataset.id!);
  };

  $(document)
    .on('pointerover', `${mentions}, .UserMentionCard`, (e) => {
      // A tap follows the link to the profile.
      if (e.pointerType === 'touch') return;

      clearTimeout(timeout);

      const target = e.currentTarget as HTMLElement;
      if (target === mention || !target.matches(mentions)) return;

      if (mention) hide();
      timeout = window.setTimeout(() => show(target), 500);
    })
    .on('pointerout', `${mentions}, .UserMentionCard`, () => {
      clearTimeout(timeout);
      timeout = window.setTimeout(hide, 250);
    });
}
