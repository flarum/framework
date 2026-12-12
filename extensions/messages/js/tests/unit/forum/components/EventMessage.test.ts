import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import mq from 'mithril-query';
import commonExtenders from '../../../../src/common/extend';
import type DialogMessage from '../../../../src/common/models/DialogMessage';
import EventMessage from '../../../../src/forum/components/EventMessage';
import Message from '../../../../src/forum/components/Message';
import MessageStream from '../../../../src/forum/components/MessageStream';
import describeEvent from '../../../../src/forum/utils/describeEvent';
import loadTranslations from '../../translations';

beforeAll(() => {
  bootstrapForum();
  app.boot();
  loadTranslations();

  commonExtenders.forEach((extender) => extender.extend(app, { name: 'flarum-messages', exports: {} } as any));
});

let nextId = 1000;

/** A notice in a conversation, about user 51 ("bob"), naming whom it names. */
function notice(type: string, eventData: object = {}, eventUsers: string[] = [], eventGroups: string[] = []): DialogMessage {
  const id = String(nextId++);

  app.store.pushPayload({
    data: {
      type: 'dialog-messages',
      id,
      attributes: { type, eventData, number: 2, createdAt: new Date().toISOString() },
      relationships: {
        user: { data: { type: 'users', id: '51' } },
        eventUsers: { data: eventUsers.map((id) => ({ type: 'users', id })) },
        eventGroups: { data: eventGroups.map((id) => ({ type: 'groups', id })) },
      },
    },
    included: [
      { type: 'users', id: '51', attributes: { username: 'bob', displayName: 'bob', slug: 'bob' } },
      { type: 'users', id: '52', attributes: { username: 'carol', displayName: 'carol', slug: 'carol' } },
      { type: 'users', id: '53', attributes: { username: 'dave', displayName: 'dave', slug: 'dave' } },
      { type: 'groups', id: '60', attributes: { nameSingular: 'Helper', namePlural: 'Helpers' } },
    ],
  } as any);

  return app.store.getById<DialogMessage>('dialog-messages', id)!;
}

describe('a message', () => {
  it('is a comment unless the server says it is a notice', () => {
    app.store.pushPayload({ data: { type: 'dialog-messages', id: '999', attributes: { contentHtml: '<p>Hi</p>' } } } as any);

    expect(app.store.getById<DialogMessage>('dialog-messages', '999')!.isComment()).toBe(true);
    expect(notice('userLeft').isComment()).toBe(false);
  });
});

describe('a notice', () => {
  it('says who left', () => {
    mq(EventMessage, { message: notice('userLeft') }).should.contain('bob left the conversation');
  });

  it('says who named the group, and what', () => {
    mq(EventMessage, { message: notice('renamed', { name: 'Ski trip' }) }).should.contain('bob named the conversation “Ski trip”');
  });

  // The whole sentence through the plain description: mithril-query reads an
  // apostrophe in contain()'s text as part of a selector.
  it("says who took the group's name away", () => {
    const message = notice('renamed', { name: null });

    mq(EventMessage, { message }).should.contain('bob removed the conversation');
    expect(describeEvent(message, true)).toBe("bob removed the conversation's name");
  });

  it('says who brought whom in', () => {
    expect(describeEvent(notice('usersAdded', { users: [52, 53] }, ['52', '53']), true)).toBe('bob added carol and dave');
  });

  it('says who took whom out', () => {
    expect(describeEvent(notice('usersRemoved', { users: [52] }, ['52']), true)).toBe('bob removed carol');
  });

  it('names someone it can no longer find as deleted', () => {
    expect(describeEvent(notice('usersAdded', { users: [99] }), true)).toBe('bob added [deleted]');
  });

  it('says who brought a group in, or took it out', () => {
    expect(describeEvent(notice('groupsAdded', { groups: [60] }, [], ['60']), true)).toBe('bob added Helpers');
    expect(describeEvent(notice('groupsRemoved', { groups: [60] }, [], ['60']), true)).toBe('bob removed Helpers');
  });

  it('shows each with its own icon', () => {
    mq(EventMessage, { message: notice('usersAdded', { users: [52] }, ['52']) }).should.have('.fa-user-plus');
    mq(EventMessage, { message: notice('groupsRemoved', { groups: [60] }, [], ['60']) }).should.have('.fa-users-slash');
  });

  it('is described in plain words for a preview', () => {
    expect(describeEvent(notice('userLeft'), true)).toBe('bob left the conversation');
  });
});

describe('the stream', () => {
  const itemFor = (message: DialogMessage) =>
    (MessageStream.prototype.messageItem.call({ attrs: {}, timeGap: () => null } as any, message) as any).children.find((child: any) => child?.tag);

  it('shows a notice as a notice', () => {
    expect(itemFor(notice('userLeft')).tag).toBe(EventMessage);
  });

  it('shows what a member wrote as a message', () => {
    app.store.pushPayload({ data: { type: 'dialog-messages', id: '998', attributes: { type: 'comment', contentHtml: '<p>Hi</p>' } } } as any);

    expect(itemFor(app.store.getById<DialogMessage>('dialog-messages', '998')!).tag).toBe(Message);
  });
});
