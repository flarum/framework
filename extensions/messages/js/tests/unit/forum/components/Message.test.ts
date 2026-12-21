import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import mq from 'mithril-query';
import Comment from 'flarum/forum/components/Comment';
import ItemList from 'flarum/common/utils/ItemList';
import commonExtenders from '../../../../src/common/extend';
import type DialogMessage from '../../../../src/common/models/DialogMessage';
import Message from '../../../../src/forum/components/Message';
import MessageStreamState from '../../../../src/forum/states/MessageStreamState';
import loadTranslations from '../../translations';

beforeAll(() => {
  bootstrapForum();
  app.boot();
  loadTranslations();

  commonExtenders.forEach((extender) => extender.extend(app, { name: 'flarum-messages', exports: {} } as any));

  (app.route as any).dialog = () => '/messages/dialog/80';
});

describe('Message content', () => {
  test('passes the message to Comment', () => {
    const message = { isHidden: () => false, contentHtml: () => '<p>Hi</p>', user: () => undefined };
    const fake = { attrs: { message }, headerItems: () => new ItemList(), isEditing: () => false };

    const content = (Message.prototype as any).content.call(fake);
    const comment = content.find((vnode: any) => vnode?.tag === Comment);

    expect(comment.attrs.post).toBe(message);
  });
});

/** A message whose author the reader may not see: the API sends no user for it. */
function messageByHiddenAuthor(): DialogMessage {
  app.store.pushPayload({
    data: {
      type: 'dialog-messages',
      id: '800',
      attributes: { type: 'comment', number: 2, contentHtml: '<p>Hi Alice</p>', createdAt: new Date().toISOString() },
      relationships: { user: { data: null }, dialog: { data: { type: 'dialogs', id: '80' } } },
    },
    included: [{ type: 'dialogs', id: '80', attributes: { type: 'direct' } }],
  } as any);

  return app.store.getById<DialogMessage>('dialog-messages', '800')!;
}

test('shows a message whose author the reader cannot see, with a placeholder avatar', () => {
  const rendered = mq(Message, { message: messageByHiddenAuthor(), state: new MessageStreamState({}) });

  rendered.should.have('.Post-side .Avatar.Post-avatar');
  rendered.should.contain('Hi Alice');
});
