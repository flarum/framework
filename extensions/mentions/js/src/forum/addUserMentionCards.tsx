import app from 'flarum/forum/app';
import UserCard from 'flarum/forum/components/UserCard';
import type User from 'flarum/common/models/User';

import { fixedHeaderBottom } from './fragments/PostQuoteButton';

// The composer's previews are posts being edited.
const mentions = '.CommentPost:not(.editing) .UserMention[data-id]';

const requested = new Set<string>();

function loadUser(id: string) {
  // A user from a payload that left out their groups would have no badges.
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

  let mention: HTMLElement;
  let timeout: number;

  const position = ({ dom }: { dom: Element }) => {
    const card = dom as HTMLElement;
    const body = mention.closest('.Post-body')!.getBoundingClientRect();
    const { top, bottom, left, right } = mention.getBoundingClientRect();

    card.style.maxWidth = `${body.width}px`;

    const { width, height } = card.getBoundingClientRect();
    const start = getComputedStyle(mention).direction === 'rtl' ? right - width : left;
    const fitsAbove = top - height >= fixedHeaderBottom();

    $(card).offset({
      top: window.scrollY + (fitsAbove ? top - height : bottom),
      left: window.scrollX + Math.max(body.left, Math.min(start, body.right - width)),
    });
  };

  const card = {
    view: () => {
      // The post may have been redrawn, or the page left, since the card was shown.
      const user = mention.isConnected && app.store.getById<User>('users', mention.dataset.id!);

      return (
        user && (
          <div className="UserMentionCard" oncreate={position} onupdate={position}>
            <UserCard user={user} className="UserCard--popover" controlsButtonClassName="Button Button--icon Button--flat" />
          </div>
        )
      );
    },
  };

  $(document)
    .on('pointerover', `${mentions}, .UserMentionCard`, (e) => {
      // A tap follows the link to the profile.
      if (e.pointerType === 'touch') return;

      clearTimeout(timeout);

      const target = e.currentTarget as HTMLElement;
      if (!target.matches(mentions)) return;

      timeout = window.setTimeout(() => {
        mention = target;
        m.mount(container, card);
        loadUser(mention.dataset.id!);
      }, 500);
    })
    .on('pointerout', `${mentions}, .UserMentionCard`, () => {
      clearTimeout(timeout);
      timeout = window.setTimeout(() => m.mount(container, null), 250);
    });
}
