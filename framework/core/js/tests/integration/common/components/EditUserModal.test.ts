import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import mq from 'mithril-query';
import { jest } from '@jest/globals';
import { app } from '../../../../src/forum';
import ModalManager from '../../../../src/common/components/ModalManager';
import EditUserModal from '../../../../src/common/components/EditUserModal';
import { extend } from '../../../../src/common/extend';
import Stream from '../../../../src/common/utils/Stream';
import type Group from '../../../../src/common/models/Group';
import type User from '../../../../src/common/models/User';

beforeAll(() => {
  bootstrapForum();
  app.boot();

  app.store.pushPayload({
    data: [
      { type: 'groups', id: '1', attributes: { nameSingular: 'Admin', namePlural: 'Admins' } },
      { type: 'users', id: '1', attributes: { username: 'admin' }, relationships: { groups: { data: [{ type: 'groups', id: '1' }] } } },
      {
        type: 'users',
        id: '5',
        // Flarum 1.x could give members an all-digit username, which 2.x no
        // longer accepts as a new value.
        attributes: { username: '12345678901234567890', email: 'member@machine.local', isEmailConfirmed: false, canEditCredentials: true },
        relationships: { groups: { data: [] } },
      },
    ],
  } as any);
});

beforeEach(() => app.modal.close());
afterEach(() => jest.restoreAllMocks());

const member = () => app.store.getById<User>('users', '5')!;

function open() {
  const save = jest.spyOn(member(), 'save').mockResolvedValue(member() as never);

  // The fields' `bidi` bindings aren't wired up in this environment, so tests
  // change values through the modal itself.
  let modal: any;
  const oninit = EditUserModal.prototype.oninit;
  jest.spyOn(EditUserModal.prototype, 'oninit').mockImplementation(function (this: any, vnode: any) {
    modal = this;
    oninit.call(this, vnode);
  });

  const manager = mq(ModalManager, { state: app.modal });

  app.modal.show(EditUserModal, { user: member() });
  manager.redraw();

  return { manager, modal, save };
}

describe('EditUserModal', () => {
  it('lets an administrator clear a bounce with the normal save action', () => {
    app.session.user = app.store.getById<User>('users', '1')!;
    member().pushAttributes({ emailBouncedAt: '2026-11-08T12:00:00Z' });
    const { manager, modal, save } = open();
    expect(modal.userIsAdmin(app.session.user)).toBe(true);
    expect(member().emailBouncedAt()).toBeTruthy();
    manager.should.have(1, 'input[name=clearEmailBounce]');
    modal.clearEmailBounce(true);
    manager.trigger('form', 'submit', {});
    expect(save.mock.calls[0][0]).toHaveProperty('emailBouncedAt', null);
    member().pushAttributes({ emailBouncedAt: null });
  });

  it('names its fields after their API attributes, so an error can focus them', () => {
    const { manager } = open();

    manager.should.have(1, 'input[name=username]');
    manager.should.have(1, 'input[name=email]');
  });

  it('does not send the username when it was not changed', () => {
    const { manager, save } = open();

    manager.trigger('form', 'submit', {});

    expect(save).toHaveBeenCalledTimes(1);
    expect(save.mock.calls[0][0]).not.toHaveProperty('username');
    expect(save.mock.calls[0][0]).toHaveProperty('email', 'member@machine.local');
  });

  it('sends the username when it was changed', () => {
    const { manager, modal, save } = open();

    modal.username('renamed');
    manager.trigger('form', 'submit', {});

    expect(save.mock.calls[0][0]).toHaveProperty('username', 'renamed');
  });

  it('does not send the username when activating the account', () => {
    const { manager, save } = open();

    manager.click('.EditUserModal .Button--block');

    expect(save).toHaveBeenCalledTimes(1);
    expect(save.mock.calls[0][0]).toEqual({ isEmailConfirmed: true });
  });

  describe('for a user who came without their groups', () => {
    const attributes = { username: 'mod', email: 'mod@machine.local', isEmailConfirmed: true, canEditCredentials: true, canEditGroups: true };
    const groups = { groups: { data: [{ type: 'groups', id: '4' }] } };
    let id = 20;

    async function openAndLoad(loaded: object) {
      const type = 'users';
      const user = app.store.pushPayload<User>({ data: { type, id: String(++id), attributes: { ...attributes } } });
      let respond = () => {};

      jest.spyOn(app.store, 'find').mockReturnValue(
        new Promise((resolve) => {
          respond = () => resolve(app.store.pushPayload({ data: { type, id: user.id(), attributes, ...loaded } }));
        }) as any
      );

      const save = jest.spyOn(user, 'save').mockResolvedValue(user as never);
      const manager = mq(ModalManager, { state: app.modal });
      app.modal.show(EditUserModal, { user });
      manager.redraw();

      manager.should.not.have('input');
      manager.should.have('.EditUserModal .LoadingIndicator');
      expect(app.store.find).toHaveBeenCalledWith('users', user.id());

      respond();
      await new Promise((resolve) => setTimeout(resolve));
      manager.redraw();

      return { manager, save };
    }

    beforeAll(() => {
      app.store.pushPayload({ data: [{ type: 'groups', id: '4', attributes: { nameSingular: 'Mod', namePlural: 'Mods' } }] });
    });

    it('waits for them and keeps them when saving', async () => {
      const { manager, save } = await openAndLoad({ relationships: groups });

      manager.trigger('form', 'submit', {});

      expect(save.mock.calls[0][0].relationships).toEqual({ groups: [app.store.getById<Group>('groups', '4')] });
    });

    it('does not undo changes made to the user in the meantime', async () => {
      const { manager, save } = await openAndLoad({
        attributes: { ...attributes, username: 'renamed', email: 'new@machine.local' },
        relationships: groups,
      });

      manager.trigger('form', 'submit', {});

      expect(save.mock.calls[0][0]).not.toHaveProperty('username');
      expect(save.mock.calls[0][0]).toHaveProperty('email', 'new@machine.local');
    });

    it('fills a field that an extension adds in setFields from the loaded user', async () => {
      const prototype = EditUserModal.prototype as any;
      const { setFields } = prototype;
      let website: Stream<string> | undefined;

      extend(prototype, 'setFields', function (this: any) {
        website = Stream(this.attrs.user.attribute('website'));
      });

      try {
        await openAndLoad({ attributes: { ...attributes, website: 'https://example.com' }, relationships: groups });
      } finally {
        prototype.setFields = setFields;
      }

      expect(website?.()).toBe('https://example.com');
    });

    it('leaves the groups alone when they are still unknown', async () => {
      const { manager, save } = await openAndLoad({});

      manager.should.have('input[name=username]');
      manager.should.not.have('.EditUserModal-groups');

      app.store.pushPayload({ data: { type: 'users', id: String(id), relationships: groups } });
      manager.redraw();

      manager.should.not.have('.EditUserModal-groups');
      manager.trigger('form', 'submit', {});

      expect(save.mock.calls[0][0].relationships).toEqual({});
    });
  });
});
