import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import type User from 'flarum/common/models/User';
import type Group from 'flarum/common/models/Group';
import commonExtenders from '../../../../src/common/extend';
import type Dialog from '../../../../src/common/models/Dialog';
import changeMembers from '../../../../src/forum/utils/changeMembers';
import chooseMembersToAdd from '../../../../src/forum/utils/chooseMembersToAdd';

beforeAll(() => {
  bootstrapForum();
  app.boot();

  commonExtenders.forEach((extender) => extender.extend(app, { name: 'flarum-messages', exports: {} } as any));
});

beforeEach(() => {
  app.store.pushPayload({
    data: { type: 'dialogs', id: '70', attributes: { type: 'group' }, relationships: { users: { data: [{ type: 'users', id: '1' }, { type: 'users', id: '2' }] }, groups: { data: [{ type: 'groups', id: '60' }] } } },
    included: [
      { type: 'users', id: '2', attributes: { username: 'carol', canMessage: true } },
      { type: 'users', id: '3', attributes: { username: 'dave', canMessage: true } },
      { type: 'users', id: '4', attributes: { username: 'frank', canMessage: true, refusesNewMessages: true } },
      { type: 'groups', id: '60', attributes: { namePlural: 'Helpers' } },
      { type: 'groups', id: '61', attributes: { namePlural: 'Others' } },
    ],
  } as any);
});

afterEach(() => jest.restoreAllMocks());

const dialog = () => app.store.getById<Dialog>('dialogs', '70')!;
const user = (id: string) => app.store.getById<User>('users', id)!;
const group = (id: string) => app.store.getById<Group>('groups', id)!;

describe('changing who is in a group', () => {
  it('asks the server to bring people and groups in, by their IDs', async () => {
    const request = jest.spyOn(app, 'request').mockImplementation((() => Promise.resolve({ data: { type: 'dialogs', id: '70' } })) as any);

    await changeMembers(dialog(), 'add', [user('3')], [group('61')]);

    expect(request).toHaveBeenCalledWith(
      expect.objectContaining({
        method: 'POST',
        url: expect.stringMatching(/\/dialogs\/70\/add-members$/),
        body: { data: { attributes: { users: [{ id: '3' }], groups: [{ id: '61' }] } } },
      })
    );
  });

  it('takes the members the server sends back', async () => {
    jest.spyOn(app, 'request').mockImplementation((() =>
      Promise.resolve({ data: { type: 'dialogs', id: '70', relationships: { users: { data: [{ type: 'users', id: '1' }] } } } })) as any);

    await changeMembers(dialog(), 'remove', [user('2')]);

    expect(dialog().users()!.map((member) => member && member.id())).toEqual(['1']);
  });
});

describe('choosing whom to bring in', () => {
  const picker = () => {
    const show = jest.spyOn(app.modal, 'show').mockImplementation(() => {});
    chooseMembersToAdd(dialog());

    return show.mock.calls[0][1] as any;
  };

  it('leaves out those already in it, and its groups', () => {
    const attrs = picker();

    expect(attrs.excluded(user('2'))).toBe(true);
    expect(attrs.excluded(user('3'))).toBe(false);
    expect(attrs.excludedGroups).toEqual([group('60')]);
  });

  it('shows who turns new conversations away as unavailable', () => {
    const attrs = picker();

    expect(attrs.unavailable(user('4'))).toBeTruthy();
    expect(attrs.unavailable(user('3'))).toBeFalsy();
  });

  it('brings in whom they pick, with the groups they pick', () => {
    const request = jest.spyOn(app, 'request').mockImplementation((() => Promise.resolve({ data: { type: 'dialogs', id: '70' } })) as any);
    const attrs = picker();

    attrs.onsubmitGroups([group('61')]);
    attrs.onsubmit([user('3')]);

    expect(request).toHaveBeenCalledWith(expect.objectContaining({ body: { data: { attributes: { users: [{ id: '3' }], groups: [{ id: '61' }] } } } }));
  });
});
