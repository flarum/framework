import { jest } from '@jest/globals';
import m from 'mithril';
import mq from 'mithril-query';
import { app } from '../../../../src/admin';
import UserListPage from '../../../../src/admin/components/UserListPage';
import UserListTable from '../../../../src/admin/components/UserListTable';
import UsersDefinition from '../../../../src/admin/resource/definitions/UsersDefinition';
import CreateUserModal from '../../../../src/admin/components/CreateUserModal';
import ResourceDeleteModal from '../../../../src/admin/components/resource/ResourceDeleteModal';
import AutocompleteDropdown from '../../../../src/common/components/AutocompleteDropdown';
import Button from '../../../../src/common/components/Button';
import EditUserModal from '../../../../src/common/components/EditUserModal';
import { extend } from '../../../../src/common/extend';
import BouncedGambit from '../../../../src/common/query/users/BouncedGambit';
import type User from '../../../../src/common/models/User';
import ViewPreferences from '../../../../src/common/resource/ViewPreferences';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import type { ResourceDescriptor } from '../../../../src/common/resource/types';
import { bootAdmin, flush, modalAttrs, modalClass, occurrences, renderPage, schemaDocument } from '../../../unit/common/resource/fixtures';
import usersDescriptor from '../../../fixtures/descriptors/users.json';

const SEARCH = '.ResourceTable-searchGroup input[type=search]';
const FILTER_CHIP = '.ResourceTable-filterPanel .ResourceTable-searchFilter';

describe('UserListPage', () => {
  let find: jest.Mock<any>;
  let users: User[];
  let descriptor: ResourceDescriptor;

  function group(id: string, nameSingular: string) {
    return app.store.pushObject({ type: 'groups', id, attributes: { nameSingular } } as any)!;
  }

  function user(id: string, attributes: Record<string, unknown> = {}, groups: string[] = []): User {
    return app.store.pushObject<User>({
      type: 'users',
      id,
      attributes: {
        username: `user${id}`,
        displayName: `User ${id}`,
        email: `user${id}@machine.local`,
        joinTime: '2021-01-01T00:00:00Z',
        canEdit: true,
        canDelete: true,
        ...attributes,
      },
      relationships: { groups: { data: groups.map((id) => ({ type: 'groups', id })) } },
    } as any)!;
  }

  function requests(): any[] {
    return find.mock.calls.filter(([type]) => type === 'users').map(([, params]) => params);
  }

  function lastModal(): [unknown, any] {
    return (app.modal.show as jest.Mock<any>).mock.calls.at(-1) as [unknown, any];
  }

  const urlQuery = () => new URLSearchParams(window.location.hash.split('?')[1]).get('q');

  /** `extend()` that `jest.restoreAllMocks()` takes off again. */
  function extendInTest(prototype: any, method: string, callback: (items: any) => void): void {
    jest.spyOn(prototype, method);
    extend(prototype, method, callback);
  }

  const rendered = () => renderPage<UserListPage>(UserListPage);

  beforeAll(() => {
    bootAdmin();
    group('4', 'Mod');
    group('5', 'Helper');
  });

  beforeEach(() => {
    clearDescriptorCache();
    ViewPreferences.clear();
    window.localStorage.clear();
    window.history.replaceState(null, '', '/admin#/users');

    app.session.user!.pushAttributes({ isAdmin: true });

    descriptor = JSON.parse(JSON.stringify(usersDescriptor));
    app.request = jest.fn(() => Promise.resolve(schemaDocument(descriptor, 'users'))) as any;

    // The descriptor loads through the real store, lists are stubbed.
    const realFind = app.store.find.bind(app.store) as any;
    users = [user('2', {}, ['4', '5']), user('3')];
    find = jest.fn((type: string, ...args: any[]) =>
      type === 'users' ? Promise.resolve(Object.assign([...users], { payload: { data: [], links: {} } })) : realFind(type, ...args)
    );
    jest.spyOn(app.store, 'find').mockImplementation(find as any);
    app.modal.show = jest.fn() as any;
    // mithril-query's DOM (domino) has no layout, so getBoundingClientRect() is missing.
    jest.spyOn(AutocompleteDropdown.prototype as any, 'updateMaxHeight').mockImplementation(() => {});
  });

  afterEach(() => {
    jest.useRealTimers();
    jest.restoreAllMocks();
  });

  test('it renders', () => {
    const page = mq(UserListPage);

    expect(page).toHaveElement('.UserListPage');
  });

  test('columns() and actionItems() fail before the table has loaded', () => {
    const page = new UserListPage();

    expect(() => page.columns()).toThrow('before columns()');
    expect(() => page.actionItems()).toThrow('before actionItems()');
  });

  describe('columns', () => {
    const names = (out: any) => out.find('thead th').map((header: Element) => header.getAttribute('data-column-name'));

    test("an extension's and the described columns take their place among the page's own", async () => {
      descriptor.fields.push(
        { name: 'location', kind: 'string', label: 'Location', ui: { column: 60 } },
        { name: 'phone', kind: 'string', label: 'Phone', ui: { column: 50, hidden: true } }
      );
      extendInTest(UserListPage.prototype, 'columns', (items) => {
        items.add('plain', { name: 'Plain', content: (account: User) => (account.id() === '2' ? 'plain-2' : null) }, 55);
      });

      const { out } = await rendered();
      const cell = (id: string, key: string) => out.first(`tr[data-user-id="${id}"] td[data-column-name=${key}]`).textContent;
      const own = ['displayName', 'joinDate', 'groupBadges', 'emailAddress'];

      expect(names(out)).toEqual(['id', 'username', ...own, 'location', 'plain', 'userActions']);
      expect(out.find('.ResourceTable-columnToggle input').map((input: HTMLInputElement) => input.name)).toEqual([
        ...own,
        'location',
        'plain',
        'phone',
      ]);
      expect(cell('2', 'plain')).toBe('plain-2');
      expect(cell('3', 'plain')).toBe(app.translator.trans('core.admin.users.grid.invalid_column_content', {}, true));
      expect(cell('2', 'location')).toBe('');
    });

    test("an extension of the table's columns() can change the page's columns", async () => {
      extendInTest(UserListTable.prototype, 'columns', (items) => {
        items.remove('emailAddress');
        items.add('extra', { name: 'Extra', content: (account: User) => `extra-${account.id()}` });
      });

      const { out } = await rendered();

      expect(names(out)).toEqual(['id', 'username', 'displayName', 'joinDate', 'groupBadges', 'extra', 'userActions']);
      expect(out).toContainRaw('extra-2');
    });

    test('an email address is hidden until it is revealed', async () => {
      const { out } = await rendered();
      const email = (id: string) => `[data-user-id="${id}"][data-column-name=emailAddress] .UserList-email`;
      const expectShown = (id: string, shown: boolean) => {
        expect(out).toHaveElementAttr(email(id), 'data-email-shown', `${shown}`);
        expect(out.has(`${email(id)} .UserList-emailAddress[aria-hidden=true]`)).toBe(!shown);
      };

      expectShown('2', false);

      out.click(`${email('2')} .UserList-emailIconBtn`);
      expectShown('2', true);
      expectShown('3', false);

      out.click(`${email('2')} .UserList-emailIconBtn`);
      expectShown('2', false);
    });

    test('the username and join date sort the list', async () => {
      const { out } = await rendered();

      out.click('th[data-column-name=username] button');
      expect(requests().at(-1)).toMatchObject({ sort: 'username' });

      out.click('th[data-column-name=joinDate] button');
      expect(requests().at(-1)).toMatchObject({ sort: 'joinedAt' });
    });
  });

  test('a CSV row has the ISO join date, the group names and no zero-width spaces', async () => {
    let csv!: Blob;
    URL.createObjectURL = jest.fn((blob: Blob) => ((csv = blob), 'blob:x')) as any;
    URL.revokeObjectURL = jest.fn() as any;
    jest.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    users = [user('2', { displayName: 'a.\u200Bb' }, ['4', '5'])];

    const { out } = await rendered();

    out.click('.ResourceTable-export');
    await flush();
    await flush();

    const text = await new Promise<string>((resolve) => {
      const reader = new FileReader();
      reader.onload = () => resolve(reader.result as string);
      reader.readAsText(csv);
    });

    expect(text.split('\r\n')[1]).toBe('"user2","a.b","2021-01-01T00:00:00.000Z","Mod; Helper","user2@machine.local"');
  });

  test('only an admin can export', async () => {
    expect((await rendered()).out).toHaveElement('.ResourceTable-export');

    app.session.user!.pushAttributes({ isAdmin: false });

    expect((await rendered()).out).not.toHaveElement('.ResourceTable-export');
  });

  test('an actionItems() item of an extension shows before "New User", the only create button', async () => {
    extendInTest(UserListPage.prototype, 'actionItems', (items) => items.add('extra', m('span.ExtExtra')));

    const { out } = await rendered();

    expect(out).toHaveElement('.ResourceTable-toolbarActions .ExtExtra + .UserListPage-createUserBtn');
    expect(out).not.toHaveElement('.ResourceTable-create');
  });

  test('the row menu has edit first, then what extensions add, then the destructive actions', async () => {
    const run = () => Promise.resolve();
    extendInTest(UsersDefinition.prototype, 'resourceActions', (items) => {
      items.add('ban', { key: 'ban', label: 'Ban', destructive: true, scope: 'row', run }, 120);
      items.add('suspend', { key: 'suspend', label: 'Suspend', scope: 'row', run }, 120);
    });
    extendInTest(UserListPage.prototype, 'userActionItems', (items) => items.add('export-data', m(Button, 'Export data')));

    const { out } = await rendered();

    expect(out.find('tr[data-user-id="2"] .ResourceTable-rowMenu .Dropdown-menu > li').map((item: Element) => item.className)).toEqual([
      'item-edit',
      'item-suspend',
      'item-export-data',
      'Dropdown-separator',
      'item-ban',
      'item-delete',
    ]);
  });

  test('loadPage() is zero-based, goToPage() one-based, and the rows stay until the page arrives', async () => {
    const { out, page } = await rendered();

    expect(requests()[0].page).toEqual({ offset: 0, limit: 50 });
    expect(out).toHaveElement('.UserListPage-grid--loaded');

    await page.loadPage(2);
    expect(requests().at(-1).page).toEqual({ offset: 100, limit: 50 });

    page.goToPage(2);
    await flush();
    expect(requests().at(-1).page).toEqual({ offset: 50, limit: 50 });
    expect(window.location.hash).toBe('#/users?page=2');

    find.mockImplementation(() => new Promise(() => {}));
    page.goToPage(1);
    out.redraw();
    expect(window.location.hash).toBe('#/users');
    expect(out).toHaveElement('.UserListPage-grid--loadingPage tr[data-user-id="2"]');
  });

  test('"New User" and edit open the modals of createModal() and editModal()', async () => {
    class OtherModal extends CreateUserModal {}

    const { out } = await rendered();
    const opened = async () => {
      out.click('.UserListPage-createUserBtn');
      const [createModal] = lastModal();
      out.click('tr[data-user-id="2"] .ResourceTable-edit');
      const [editModal, attrs] = lastModal();

      return [await modalClass(createModal), await modalClass(editModal), attrs.user.id()];
    };

    expect(await opened()).toEqual([CreateUserModal, EditUserModal, '2']);

    jest.spyOn(UserListPage.prototype, 'createModal').mockReturnValue(OtherModal);
    jest.spyOn(UserListPage.prototype, 'editModal').mockReturnValue(OtherModal);

    expect(await opened()).toEqual([OtherModal, OtherModal, '2']);
  });

  test('the list reloads once a user was created', async () => {
    const { out } = await rendered();

    out.click('.UserListPage-createUserBtn');
    lastModal()[1].onCreated(user('9'));

    expect(requests()).toHaveLength(2);
  });

  test('users are deleted one by one, and the dialog says that their posts stay', async () => {
    const { out } = await rendered();

    expect(out).not.toHaveElement('.ResourceTable-selectAll');

    out.click('tr[data-user-id="2"] .ResourceTable-delete');
    const dialog = mq(ResourceDeleteModal, modalAttrs(lastModal()[1]));

    expect(occurrences(dialog, 'core.admin.users.delete_confirmation')).toBe(1);
    expect(occurrences(dialog, 'core.lib.resource.bulk.delete_confirmation')).toBe(1);
  });

  test('the group filter labels groups like the groups field and leaves out the guest group', async () => {
    const filter = (await new UsersDefinition().load()).filters().get('group');

    expect(filter.input).toMatchObject({ type: 'relation', related: 'groups', display: 'nameSingular' });
    expect(filter.exclude!(group('2', 'Guest'))).toBe(true);
    expect(filter.exclude!(group('4', 'Mod'))).toBe(false);
  });

  describe('search filters', () => {
    const userGambits = () => app.search.gambits.for('users').filter((gambit) => gambit.enabled());
    const searchInput = (out: any) => out.first(SEARCH) as HTMLInputElement;

    test('it searches for the query in the URL, so other pages can link to a filtered list', async () => {
      window.history.replaceState(null, '', '/admin#/users?q=group%3AMods');

      const { out } = await rendered();

      expect(requests()[0].filter).toEqual({ q: 'group:Mods' });
      expect(searchInput(out).value).toBe('group:Mods');
    });

    test('it keeps the query in the URL', async () => {
      const { out } = await rendered();

      jest.useFakeTimers();
      out.setValue(SEARCH, 'group:Mods');
      await jest.runAllTimersAsync();

      expect(urlQuery()).toBe('group:Mods');
    });

    test('it shows every user filter as a chip, also without described filters', async () => {
      descriptor.filters = [];

      const { out } = await rendered();

      expect(userGambits().length).toBeGreaterThan(0);
      expect(out.find(FILTER_CHIP)).toHaveLength(userGambits().length);
    });

    test('a filter chip starts that filter in the search, which waits for its value', async () => {
      const { out } = await rendered();
      const key = userGambits()[0].suggestion().key;
      // domino has no text selection.
      const setSelectionRange = ((searchInput(out) as any).setSelectionRange = jest.fn());

      jest.useFakeTimers();
      out.click(FILTER_CHIP);
      await jest.runAllTimersAsync();
      out.redraw();

      expect(searchInput(out).value).toBe(key + ':');
      expect(setSelectionRange).toHaveBeenCalledWith(key.length + 1, key.length + 1);
      expect(requests()).toHaveLength(1);
    });

    test('a complete filter chip searches for it, after the text already in the search', async () => {
      jest.spyOn(BouncedGambit.prototype, 'enabled').mockReturnValue(true);
      window.history.replaceState(null, '', '/admin#/users?q=user');

      const { out } = await rendered();

      jest.useFakeTimers();
      out.click(`${FILTER_CHIP}[data-filter="is:bounced"]`);
      await jest.runAllTimersAsync();

      expect(requests().at(-1).filter).toEqual({ q: 'user is:bounced' });
      expect(urlQuery()).toBe('user is:bounced');
    });
  });
});
