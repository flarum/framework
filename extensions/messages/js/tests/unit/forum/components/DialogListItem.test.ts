import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import mq from 'mithril-query';
import commonExtenders from '../../../../src/common/extend';
import type Dialog from '../../../../src/common/models/Dialog';
import DialogListItem from '../../../../src/forum/components/DialogListItem';
import loadTranslations from '../../translations';

beforeAll(() => {
  // jsdom has no innerText, which a message's plain content is read from.
  if (!('innerText' in HTMLElement.prototype)) {
    Object.defineProperty(HTMLElement.prototype, 'innerText', {
      get() {
        return this.textContent;
      },
    });
  }

  bootstrapForum();
  app.boot();
  loadTranslations();

  commonExtenders.forEach((extender) => extender.extend(app, { name: 'flarum-messages', exports: {} } as any));

  // The forum's own route helper; its extenders also bring in flarum/deck's.
  (app.route as any).dialog = (dialog: Dialog) => '/messages/dialog/' + dialog.id();
});

let nextId = 700;

/** A conversation between the viewer (user 1) and others, its last message written by `lastBy`. */
function conversation(type: string, others: string[], lastBy: string, title: string): Dialog {
  const id = String(nextId++);

  app.store.pushPayload({
    data: {
      type: 'dialogs',
      id,
      attributes: { type, title, lastMessageAt: new Date().toISOString(), unreadCount: 0 },
      relationships: {
        users: { data: ['1', ...others].map((userId) => ({ type: 'users', id: userId })) },
        lastMessage: { data: { type: 'dialog-messages', id } },
      },
    },
    included: [
      ...others.map((userId) => ({ type: 'users', id: userId, attributes: { username: 'user' + userId, displayName: 'user' + userId } })),
      {
        type: 'dialog-messages',
        id,
        attributes: { contentHtml: '<p>See you there</p>' },
        relationships: { user: { data: { type: 'users', id: lastBy } } },
      },
    ],
  } as any);

  return app.store.getById<Dialog>('dialogs', id)!;
}

describe('a group in the conversation list', () => {
  it('is named by its title', () => {
    const item = mq(DialogListItem, { dialog: conversation('group', ['31', '32', '33'], '31', 'user31, user32, user33') });

    item.should.contain('user31, user32, user33');
  });

  it('shows two of its members, one over the other', () => {
    const item = mq(DialogListItem, { dialog: conversation('group', ['31', '32', '33'], '31', 'user31, user32, user33') });

    item.should.have(2, '.DialogListItem-avatar--group .Avatar');
  });

  // Everyone else has left: one avatar, full size, not half a stack.
  it('shows a group down to one other member with their avatar alone', () => {
    const item = mq(DialogListItem, { dialog: conversation('group', ['35'], '35', 'user35') });

    item.should.not.have('.DialogListItem-avatar--group');
    item.should.have(1, '.DialogListItem-avatar .Avatar');
  });

  it('says who wrote the last message', () => {
    const item = mq(DialogListItem, { dialog: conversation('group', ['31', '32'], '32', 'user31, user32') });

    item.should.contain('user32: See you there');
  });

  it("still says when the last message is the viewer's own", () => {
    const item = mq(DialogListItem, { dialog: conversation('group', ['31', '32'], '1', 'user31, user32') });

    item.should.contain('You: See you there');
  });
});

describe('a notice as the last thing in a group', () => {
  it('is what the preview says happened', () => {
    const dialog = conversation('group', ['36', '37'], '36', 'user36, user37');
    dialog.lastMessage()!.pushAttributes({ type: 'userLeft', eventData: {}, contentHtml: null });

    mq(DialogListItem, { dialog }).should.contain('user36 left the conversation');
  });
});

describe('a direct conversation in the list', () => {
  it("is named by the other member, with their avatar, and the preview isn't prefixed", () => {
    const item = mq(DialogListItem, { dialog: conversation('direct', ['34'], '34', 'Messaging user34') });

    item.should.contain('user34');
    item.should.not.have('.DialogListItem-avatar--group');
    item.should.not.contain('user34: See you there');
  });
});

it('shortens a long last message without cutting a character in half', () => {
  const dialog = conversation('direct', ['41'], '41', 'Messaging user41');
  dialog.lastMessage()!.pushAttributes({ contentHtml: '<p>' + 'a'.repeat(79) + '𠮷b</p>' });

  const preview = mq(DialogListItem, { dialog }).first('.DialogListItem-lastMessage').textContent;

  expect(preview).toBe('a'.repeat(79) + '...');
});

it('uses the addressed Group badge in the conversation list', () => {
  const dialog = conversation('group', [], '1', 'Moderators');
  app.store.pushPayload({
    data: { type: 'groups', id: '4', attributes: { namePlural: 'Moderators', nameSingular: 'Moderator', icon: 'fas fa-users' } },
  } as any);
  dialog.pushData({ relationships: { groups: { data: [{ type: 'groups', id: '4' }] } } });
  const item = mq(DialogListItem, { dialog });
  item.should.have('.DialogListItem-avatar .Badge');
  item.should.not.have('.DialogListItem-avatar .Avatar');
});

/** Addresses `dialog` to these groups, as the API includes them. */
function addressTo(dialog: Dialog, groups: Array<[string, string]>): void {
  groups.forEach(([id, name]) =>
    app.store.pushPayload({ data: { type: 'groups', id, attributes: { namePlural: name + 's', nameSingular: name, icon: 'fas fa-users' } } } as any)
  );
  dialog.pushData({ relationships: { groups: { data: groups.map(([id]) => ({ type: 'groups', id })) } } });
}

describe('a conversation addressed to groups in the list', () => {
  it('stacks two of its groups, as it does two members', () => {
    const dialog = conversation('group', [], '1', 'Editors, Moderators');
    addressTo(dialog, [
      ['4', 'Moderator'],
      ['5', 'Editor'],
    ]);
    const item = mq(DialogListItem, { dialog });

    item.should.have(2, '.DialogListItem-avatar--group > .Badge');
    item.should.have('.DialogListItem-avatar--group > .Badge--group--4:first-child');
    item.should.have('.DialogListItem-avatar--group > .Badge--group--5:nth-child(2)');
  });

  it('stacks its group before its other members', () => {
    const dialog = conversation('group', ['38', '39'], '38', 'Editors, user38, user39');
    addressTo(dialog, [['5', 'Editor']]);
    const item = mq(DialogListItem, { dialog });

    item.should.have('.DialogListItem-avatar--group > .Badge--group--5:first-child');
    item.should.have(1, '.DialogListItem-avatar--group > .Avatar');
  });

  // The list item is named in its title; a tooltip over the tile would only repeat it.
  it("gives a group's badge no tooltip", () => {
    const dialog = conversation('group', ['40'], '40', 'Editors, user40');
    addressTo(dialog, [['5', 'Editor']]);
    const item = mq(DialogListItem, { dialog });

    item.should.not.have('.DialogListItem-avatar .Badge[aria-label]');
    item.should.not.have('.DialogListItem-avatar .Badge[role=img]');
  });
});
