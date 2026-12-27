import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import m from 'mithril';
import mq from 'mithril-query';
import { jest } from '@jest/globals';
import DialogListState from '../../../../src/forum/states/DialogListState';
import DetailsModal from '../../../../src/forum/components/DetailsModal';
import loadTranslations from '../../translations';
import commonExtenders from '../../../../src/common/extend';
import Dialog from '../../../../src/common/models/Dialog';
import MessagesPageHero from '../../../../src/forum/components/MessagesPageHero';
import Tooltip from 'flarum/common/components/Tooltip';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';

beforeAll(() => {
  bootstrapForum();
  app.boot();
  loadTranslations();

  commonExtenders.forEach((extender) => extender.extend(app, { name: 'flarum-messages', exports: {} } as any));
});

beforeEach(() => app.session.user!.pushAttributes({ canSendAnyMessage: true }));

let nextId = 400;

/**
 * A conversation between the viewer and someone else, as the dialog's own
 * endpoint describes it to the viewer.
 */
function conversation(recipient: { canSendAnyMessage: boolean }, dialog: { canSendMessage: boolean; anyoneCanReply: boolean }): Dialog {
  const id = String(nextId++);

  app.store.pushPayload({
    data: {
      type: 'dialogs',
      id,
      attributes: dialog,
      relationships: {
        users: {
          data: [
            { type: 'users', id: '1' },
            { type: 'users', id },
          ],
        },
      },
    },
    included: [{ type: 'users', id, attributes: { username: 'user' + id, displayName: 'User ' + id, ...recipient } }],
  } as any);

  return app.store.getById<Dialog>('dialogs', id)!;
}

describe("a conversation's header", () => {
  it("puts the other member's badge tooltips in body", () => {
    const dialog = conversation({ canSendAnyMessage: true }, { canSendMessage: true, anyoneCanReply: false });
    app.store.pushPayload({ data: [{ type: 'groups', id: '1', attributes: { nameSingular: 'Admin', namePlural: 'Admins', icon: 'fas fa-wrench' } }] } as any);
    dialog.recipient()!.pushData({ relationships: { groups: { data: [{ type: 'groups', id: '1' }] } } });

    const badges = (vnode: any): any[] => (vnode?.attrs && 'tooltipContainer' in vnode.attrs ? [vnode] : (vnode?.children || []).flatMap?.(badges) || []);
    const found = [hero(dialog).info()].flat(Infinity).flatMap(badges);

    expect(found.map((badge: any) => badge.attrs.tooltipContainer)).toEqual(['body']);
  });

  it('leaves badges that are not Badge components as they are', () => {
    const dialog = conversation({ canSendAnyMessage: true }, { canSendMessage: true, anyoneCanReply: false });
    const plain = m('span.Badge', { title: 'Custom' });
    jest.spyOn(dialog.recipient()!, 'badges').mockImplementation(() => {
      const items = new ItemList<Mithril.Children>();
      items.add('custom', plain);
      return items;
    });

    hero(dialog).info();

    expect(plain.attrs).not.toHaveProperty('tooltipContainer');
    jest.restoreAllMocks();
  });
});

const saysCannotReply = (dialog: Dialog) => MessagesPageHero.prototype.recipientCannotReply.call({ attrs: { dialog } } as any);

describe("the conversation's 'cannot reply' notice", () => {
  it("shows when the other member can't reply and the conversation is closed to them", () => {
    expect(saysCannotReply(conversation({ canSendAnyMessage: false }, { canSendMessage: false, anyoneCanReply: false }))).toBe(true);
  });

  // An account anonymised by flarum/gdpr: nobody can write to it, however
  // open the conversation was.
  it("shows when the conversation was opened to replies but the viewer still can't send", () => {
    expect(saysCannotReply(conversation({ canSendAnyMessage: false }, { canSendMessage: false, anyoneCanReply: true }))).toBe(true);
  });

  it('does not show when the viewer can send here anyway', () => {
    expect(saysCannotReply(conversation({ canSendAnyMessage: false }, { canSendMessage: true, anyoneCanReply: false }))).toBe(false);
    expect(saysCannotReply(conversation({ canSendAnyMessage: false }, { canSendMessage: true, anyoneCanReply: true }))).toBe(false);
  });

  it('does not show between two members who can both send', () => {
    expect(saysCannotReply(conversation({ canSendAnyMessage: true }, { canSendMessage: true, anyoneCanReply: false }))).toBe(false);
  });

  // They aren't told whether anyone else can send.
  it("does not show to a viewer who can't send messages themselves", () => {
    app.session.user!.pushAttributes({ canSendAnyMessage: false });

    expect(saysCannotReply(conversation({ canSendAnyMessage: false }, { canSendMessage: false, anyoneCanReply: false }))).toBe(false);
  });
});

/** A group of the viewer and the given others, as the dialog's own endpoint describes it to the viewer. */
function group(others: { canSendAnyMessage: boolean }[], dialog: { canSendMessage?: boolean; anyoneCanReply?: boolean; canAddMembers?: boolean; canRemoveMembers?: boolean; canRemoveAdministrators?: boolean } = { canSendMessage: true, anyoneCanReply: false }): Dialog {
  const id = String(nextId++);
  const userIds = others.map(() => String(nextId++));

  app.store.pushPayload({
    data: {
      type: 'dialogs',
      id,
      attributes: { ...dialog, type: 'group', title: userIds.map((userId) => 'user' + userId).join(', ') },
      relationships: { users: { data: ['1', ...userIds].map((userId) => ({ type: 'users', id: userId })) } },
    },
    included: userIds.map((userId, i) => ({ type: 'users', id: userId, attributes: { username: 'user' + userId, ...others[i] } })),
  } as any);

  return app.store.getById<Dialog>('dialogs', id)!;
}

function hero(dialog: Dialog, onleave = jest.fn()) {
  const instance = Object.create(MessagesPageHero.prototype);
  instance.attrs = { dialog, onleave };

  return instance as MessagesPageHero & { attrs: { dialog: Dialog; onleave: jest.Mock } };
}

describe('a group conversation', () => {
  afterEach(() => jest.restoreAllMocks());

  // Others can still answer: one member who can't is nothing to point out.
  it("never says a member can't reply", () => {
    expect(saysCannotReply(group([{ canSendAnyMessage: false }, { canSendAnyMessage: true }], { canSendMessage: false, anyoneCanReply: false }))).toBe(false);
  });

  it('is headed with its title and how many are in it', () => {
    const header = mq(m('div', hero(group([{ canSendAnyMessage: true }, { canSendAnyMessage: true }])).info()));

    header.should.have('.MessagesPageHero-title');
    header.should.contain('3 members');
  });

  it('shows who is in it when the member count is clicked', () => {
    const show = jest.spyOn(app.modal, 'show').mockImplementation(() => {});
    const dialog = group([{ canSendAnyMessage: true }, { canSendAnyMessage: true }]);

    mq(m('div', hero(dialog).info())).click('.MessagesPageHero-members');

    expect(show).toHaveBeenCalledWith(DetailsModal, expect.objectContaining({ dialog }));
  });

  it('takes more people where the member may bring them in', () => {
    expect(hero(group([{ canSendAnyMessage: true }], { canAddMembers: true })).controlItems().has('addMembers')).toBe(true);
    expect(hero(group([{ canSendAnyMessage: true }], { canAddMembers: false })).controlItems().has('addMembers')).toBe(false);
  });

  it('can be left', () => {
    expect(hero(group([{ canSendAnyMessage: true }, { canSendAnyMessage: true }])).controlItems().has('leave')).toBe(true);
  });

  it('is left only once the member confirms, and then closed', async () => {
    app.dialogs = new DialogListState({}, 1);
    app.dropdownDialogs = new DialogListState({}, 1, 5);
    const request = jest.spyOn(app, 'request').mockImplementation((() => Promise.resolve(null)) as any);
    const confirm = jest.spyOn(app, 'confirm');
    const target = hero(group([{ canSendAnyMessage: true }, { canSendAnyMessage: true }]));

    confirm.mockResolvedValue(false);
    await target.leave();
    expect(request).not.toHaveBeenCalled();

    confirm.mockResolvedValue(true);
    await target.leave();
    expect(request).toHaveBeenCalledTimes(1);
    expect(target.attrs.onleave).toHaveBeenCalled();
  });
});

describe('renaming a group', () => {
  it('is offered where the server allows it', () => {
    const dialog = group([{ canSendAnyMessage: true }, { canSendAnyMessage: true }]);

    dialog.pushAttributes({ canRename: true });
    expect(hero(dialog).controlItems().has('rename')).toBe(true);

    dialog.pushAttributes({ canRename: false });
    expect(hero(dialog).controlItems().has('rename')).toBe(false);
  });
});

describe('a direct conversation', () => {
  it("can't be left: there would be nobody in it", () => {
    expect(hero(conversation({ canSendAnyMessage: true }, { canSendMessage: true, anyoneCanReply: false })).controlItems().has('leave')).toBe(false);
  });
});

describe('a conversation addressed to a Flarum Group', () => {
  it('shows the Group and opens participant details without claiming the individual list is its whole audience', () => {
    const dialog = group([]);
    app.store.pushPayload({ data: { type: 'groups', id: '4', attributes: { namePlural: 'Moderators', nameSingular: 'Moderator', icon: 'fas fa-users' } } } as any);
    dialog.pushData({ relationships: { groups: { data: [{ type: 'groups', id: '4' }] } } });
    const header = mq(m('div', hero(dialog).info()));
    header.should.contain('Participants');
    header.should.not.contain('1 member');
    const details = new (DetailsModal as any)();
    details.attrs = { dialog };
    mq(m('div', details.content())).should.contain('Moderators');
  });
});

describe("a group conversation's avatars", () => {
  const avatars = (dialog: Dialog) => mq(m('div', hero(dialog).avatar()));

  it('shows its Groups first, then its members, three in all, and counts the rest', () => {
    const dialog = group([{ canSendAnyMessage: true }, { canSendAnyMessage: true }, { canSendAnyMessage: true }]);
    app.store.pushPayload({
      data: [
        { type: 'groups', id: '1', attributes: { namePlural: 'Admins', nameSingular: 'Admin', icon: 'fas fa-wrench' } },
        { type: 'groups', id: '5', attributes: { namePlural: 'Team', nameSingular: 'Team member', icon: 'fas fa-comment' } },
      ],
    } as any);
    dialog.pushData({ relationships: { groups: { data: ['1', '5'].map((id) => ({ type: 'groups', id })) } } });

    const header = avatars(dialog);

    header.should.have(2, '.MessagesPageHero-group');
    header.should.have(1, '.Avatar');
    header.should.contain('+2');
  });

  it('names each Group and member it shows', () => {
    const dialog = group([{ canSendAnyMessage: true }]);
    app.store.pushPayload({ data: [{ type: 'groups', id: '6', attributes: { namePlural: 'Helpers', nameSingular: 'Helper', icon: 'fas fa-life-ring' } }] } as any);
    dialog.pushData({ relationships: { groups: { data: [{ type: 'groups', id: '6' }] } } });
    const member = dialog.recipients()[0];
    member.pushAttributes({ displayName: 'Member Name' });

    const tooltips = (vnode: any): any[] => (vnode?.tag === Tooltip ? [vnode] : (vnode?.children || []).flatMap?.(tooltips) || []);
    const tiles = tooltips(hero(dialog).avatar());

    // In `body`, where a theme's header stacked over the hero can't cover them.
    expect(tiles.map((tile: any) => [tile.attrs.text, tile.attrs.container])).toEqual([
      ['Helpers', 'body'],
      ['Member Name', 'body'],
    ]);
    avatars(dialog).should.have('.MessagesPageHero-group[role="img"][aria-label="Helpers"]');
  });

  it('shows only members when no Group is addressed, and nothing to count when they fit', () => {
    const header = avatars(group([{ canSendAnyMessage: true }, { canSendAnyMessage: true }]));

    header.should.not.have('.MessagesPageHero-group');
    header.should.have(2, '.Avatar');
    header.should.not.have('.MessagesPageHero-more');
  });
});

describe('the hero', () => {
  const rendered = (dialog: Dialog | null, attrs: Record<string, unknown> = {}) => {
    const instance = Object.create(MessagesPageHero.prototype);
    instance.attrs = { dialog, ...attrs };

    return mq(m('div', instance.view()));
  };

  it('heads the page when no conversation is open', () => {
    const hero = rendered(null);

    hero.should.have('.Hero-title');
    hero.should.not.have('.MessagesPageHero-dialog');
  });

  it('heads the open conversation with who it is with, in place of the page', () => {
    const dialog = conversation({ canSendAnyMessage: true }, { canSendMessage: true, anyoneCanReply: false });
    const output = rendered(dialog);

    output.should.contain(String(dialog.recipient()!.displayName()));
    output.should.have('h1.MessagesPageHero-title');
    output.should.have('.MessagesPageHero-controls');
    output.should.not.have('.Hero-subtitle');
  });

  it('keeps the band for a conversation that is still loading', () => {
    const output = rendered(null, { loading: true });

    output.should.have('.MessagesPageHero--dialog .MessagesPageHero-dialog[aria-busy=true]');
    output.should.not.have('.Hero-title');
  });
});

describe("a group conversation's details", () => {
  const removable = (canRemoveAdministrators: boolean) => {
    const dialog = group([{ canSendAnyMessage: true }, { canSendAnyMessage: true }], { canRemoveMembers: true, canRemoveAdministrators });
    const [admin, member] = dialog.recipients();
    app.store.pushPayload({ data: { type: 'groups', id: '1', attributes: { namePlural: 'Admins', nameSingular: 'Admin' } } } as any);
    admin.pushData({ attributes: { displayName: 'Ada' }, relationships: { groups: { data: [{ type: 'groups', id: '1' }] } } });
    dialog.pushData({ relationships: { groups: { data: [{ type: 'groups', id: '1' }] } } });
    member.pushAttributes({ displayName: 'Max' });

    const details = new (DetailsModal as any)();
    details.attrs = { dialog };
    const view = mq(m('div', details.content()));

    return Array.from(view.find('.DetailsModal-remove')).map((button: any) => button.getAttribute('aria-label'));
  };

  it('offers to take administrators out only to those who may', () => {
    expect(removable(true)).toEqual(['Remove Admins', 'Remove Ada', 'Remove Max']);
    expect(removable(false)).toEqual(['Remove Max']);
  });
});
