import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import PageState from 'flarum/common/states/PageState';
import { jest } from '@jest/globals';
import type User from 'flarum/common/models/User';
import commonExtenders from '../../../../src/common/extend';
import openComposeLink, { openQueuedComposeLink, parseComposeLink, queryOf, queueComposeLink } from '../../../../src/forum/utils/openComposeLink';

beforeAll(() => {
  bootstrapForum();
  app.boot();

  commonExtenders.forEach((extender) => extender.extend(app, { name: 'flarum-messages', exports: {} } as any));

  app.store.pushPayload({
    data: [
      { type: 'users', id: '2', attributes: { username: 'alice', canSendAnyMessage: true, canMessage: true } },
      { type: 'users', id: '3', attributes: { username: 'bob', canSendAnyMessage: true, canMessage: true } },
      { type: 'users', id: '4', attributes: { username: 'Bob', canSendAnyMessage: true, canMessage: true } },
      { type: 'users', id: '5', attributes: { username: 'frank', canSendAnyMessage: true, canMessage: true, refusesNewMessages: true } },
      { type: 'users', id: '6', attributes: { username: 'Carol', canSendAnyMessage: true, canMessage: true } },
      { type: 'users', id: '7', attributes: { username: 'dave', canSendAnyMessage: true, canMessage: true } },
      { type: 'groups', id: '4', attributes: { nameSingular: 'Mod', namePlural: 'Mods', canMessage: true } },
      { type: 'groups', id: '3', attributes: { nameSingular: 'Member', namePlural: 'Members', canMessage: false } },
    ],
  } as any);
});

const user = (id: string) => app.store.getById<User>('users', id)!;

describe('parseComposeLink', () => {
  it('reads a query as browsers and URL builders write it', () => {
    expect(parseComposeLink('to=alice,bob&to=carol&groups=4&content=Hello+there%2C+1%2B1%3D2')).toEqual({
      usernames: ['alice', 'bob', 'carol'],
      groupIds: ['4'],
      content: 'Hello there, 1+1=2',
      malformed: 0,
    });
  });

  it('keeps text that looks like a boolean, and a raw "=" in a value', () => {
    expect(parseComposeLink('to=true&content=false').usernames).toEqual(['true']);
    expect(parseComposeLink('to=true&content=false').content).toBe('false');
    expect(parseComposeLink('content=1=2').content).toBe('1=2');
  });

  it('counts what cannot be a username or group ID without keeping it', () => {
    const link = parseComposeLink('to=alice, ,Your account is locked,al,alice&groups=4,constructor,0,4294967296');

    expect(link.usernames).toEqual(['alice']);
    expect(link.groupIds).toEqual(['4']);
    expect(link.malformed).toBe(5);
  });

  it('needs nothing', () => {
    expect(parseComposeLink('')).toEqual({ usernames: [], groupIds: [], content: '', malformed: 0 });
  });
});

describe('queryOf', () => {
  it('keeps a question mark that is part of a value', () => {
    expect(parseComposeLink(queryOf('/messages/compose?to=alice&content=Free?+Call+me')).content).toBe('Free? Call me');
  });

  it('leaves out the fragment, and is empty without a query', () => {
    expect(queryOf('/messages/compose?to=alice#top')).toBe('to=alice');
    expect(queryOf('/messages/compose')).toBe('');
  });
});

describe('openComposeLink', () => {
  let load: jest.SpiedFunction<typeof app.composer.load>;
  let alert: jest.SpiedFunction<typeof app.alerts.show>;
  let find: jest.SpiedFunction<any>;
  let trans: jest.SpiedFunction<any>;

  beforeEach(() => {
    app.forum.pushAttributes({ canSearchUsers: true, messagesMaxRecipients: 10 });
    app.current = new PageState(null, { routeName: 'messages' });

    load = jest.spyOn(app.composer, 'load').mockImplementation(async (componentClass: any, attrs: any) => {
      app.composer.body = { componentClass, attrs };
    });
    jest.spyOn(app.composer, 'show').mockImplementation(() => {});
    jest.spyOn(app.composer, 'isVisible').mockReturnValue(false);
    alert = jest.spyOn(app.alerts, 'show').mockImplementation(() => 0 as any);
    trans = jest.spyOn(app.translator, 'trans');

    find = jest.spyOn(app.store, 'find').mockImplementation(async (type: string, params: any) => {
      const q = params.filter.q.toLowerCase();

      return ['2', '3', '4', '5', '6', '7'].map(user).filter((u) => u.username().toLowerCase().includes(q)) as any;
    });
  });

  afterEach(() => jest.restoreAllMocks());

  const loaded = () => load.mock.calls[0]?.[1] as any;
  const searched = () => find.mock.calls.map((call: any) => call[1].filter.q);
  const skipped = () => trans.mock.calls.find((call) => call[0] === 'flarum-messages.forum.compose_link.recipients_skipped_text')?.[1];

  it('fills in the composer, and sends nothing', async () => {
    await openComposeLink(parseComposeLink('to=alice&groups=4&content=Hi'));

    expect(loaded().recipients).toEqual([user('2')]);
    expect(loaded().recipientGroups.map((g: any) => g.id())).toEqual(['4']);
    expect(loaded().originalContent).toBe('Hi');
    expect(alert).not.toHaveBeenCalled();
  });

  it('prefers the username spelled as in the link, and leaves out an ambiguous one', async () => {
    await openComposeLink(parseComposeLink('to=Bob,BOB'));

    expect(loaded().recipients).toEqual([user('4')]);
    expect(skipped().recipients).toBe('BOB');
  });

  it('matches a single username whatever its case', async () => {
    await openComposeLink(parseComposeLink('to=carol'));

    expect(loaded().recipients).toEqual([user('6')]);
  });

  it('names who could not be added: unknown, refusing, the sender, and groups that cannot be messaged', async () => {
    await openComposeLink(parseComposeLink('to=nobody,frank,admin,alice&groups=3,99'));

    expect(loaded().recipients).toEqual([user('2')]);
    expect(skipped()).toEqual({ count: 5, recipients: 'nobody, frank, admin, Members, 99' });
  });

  it('counts the malformed with the others, for the plural', async () => {
    await openComposeLink(parseComposeLink('to=a b,c d,e f'));

    expect(skipped().count).toBe(3);
  });

  it('does not let names that cannot be added take the places of those that can', async () => {
    app.forum.pushAttributes({ messagesMaxRecipients: 2 });

    await openComposeLink(parseComposeLink('to=nobody,alice,dave,bob'));

    expect(loaded().recipients).toEqual([user('2'), user('7')]);
    // Looked up as places are left, and no further: bob is only counted.
    expect(searched()).toEqual(['nobody', 'alice', 'dave']);
    expect(skipped()).toEqual({ count: 2, recipients: expect.stringMatching(/^nobody, /) });
  });

  it('looks nobody up without permission to search users', async () => {
    app.forum.pushAttributes({ canSearchUsers: false });

    await openComposeLink(parseComposeLink('to=alice&groups=4'));

    expect(find).not.toHaveBeenCalled();
    expect(loaded().recipients).toEqual([]);
    expect(skipped().count).toBe(1);
  });

  it('does not open once the member has left the page', async () => {
    const opening = openComposeLink(parseComposeLink('to=alice'));
    app.current = new PageState(null, { routeName: 'dialog' });
    await opening;

    expect(load).not.toHaveBeenCalled();
  });

  it('does not open over a composer the member opened meanwhile', async () => {
    const opening = openComposeLink(parseComposeLink('to=alice'));
    (app.composer.isVisible as jest.Mock<any>).mockReturnValue(true);
    await opening;

    expect(load).not.toHaveBeenCalled();
  });

  it('opens only the last of two links followed in quick succession', async () => {
    const first = openComposeLink(parseComposeLink('to=alice&content=first'));
    const second = openComposeLink(parseComposeLink('to=alice&content=second'));
    await Promise.all([first, second]);

    expect(load).toHaveBeenCalledTimes(1);
    expect(loaded().originalContent).toBe('second');
  });

  it('says nothing when the member keeps a draft instead', async () => {
    load.mockResolvedValue(undefined);
    app.composer.body = { attrs: {} } as any;

    await openComposeLink(parseComposeLink('to=nobody'));

    expect(app.composer.show).not.toHaveBeenCalled();
    expect(alert).not.toHaveBeenCalled();
  });

  it('opens a queued link once', async () => {
    queueComposeLink(parseComposeLink('to=alice'));
    openQueuedComposeLink();
    openQueuedComposeLink();
    await new Promise((resolve) => setTimeout(resolve, 0));

    expect(load).toHaveBeenCalledTimes(1);
  });
});
