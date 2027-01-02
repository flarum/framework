import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import UserListPage from '../../../../src/admin/components/UserListPage';
import { app } from '../../../../src/admin';
import type User from '../../../../src/common/models/User';
import { jest } from '@jest/globals';
import mq from 'mithril-query';
import m from 'mithril';
import type Mithril from 'mithril';

beforeAll(() => bootstrapAdmin());

describe('UserListPage', () => {
  const originalRouteParam = m.route.param;
  const originalFind = app.store.find;

  let routeParams: Record<string, string | undefined>;
  let findCalls: any[][];

  beforeAll(() => {
    app.boot();
  });

  beforeEach(() => {
    routeParams = {};
    findCalls = [];

    // @ts-ignore
    m.route.param = (key?: string) => (key ? routeParams[key] : routeParams);

    // @ts-ignore
    app.store.find = (...args: any[]) => {
      findCalls.push(args);
      return Promise.resolve([]);
    };

    window.history.replaceState(null, '', '/admin#/users');
  });

  afterEach(() => {
    m.route.param = originalRouteParam;
    app.store.find = originalFind;
  });

  const flushAsync = () => new Promise((resolve) => setTimeout(resolve, 0));

  const userGambits = () => app.search.gambits.for('users').filter((gambit) => gambit.enabled());

  const searchInput = (header: any) => header.find('input[type=search]')[0] as HTMLInputElement;

  const loadedPage = async () => {
    let page!: UserListPage;
    mq(UserListPage, { oninit: (vnode: Mithril.Vnode<{}, UserListPage>) => (page = vnode.state) });
    await flushAsync();

    return page;
  };

  /**
   * Load the page, then render its header: the test DOM (domino) cannot
   * parse the grid's `--columns` custom property, so the loaded grid itself
   * can't be rendered here.
   */
  const loadedHeader = async () => {
    const page = await loadedPage();
    const header = mq({ view: () => m('.UserListPage-header', page.headerItems().toArray()) });

    // The autocomplete dropdown measures the input, which domino can't do.
    (searchInput(header) as any).getBoundingClientRect = () => ({ bottom: 0 });

    return header;
  };

  test('it renders', () => {
    const page = mq(UserListPage);

    expect(page).toHaveElement('.UserListPage');
  });

  test('it searches for the query in the URL, so other pages can link to a filtered list', async () => {
    routeParams = { q: 'group:Mods' };

    const header = await loadedHeader();

    expect(findCalls[0][1].filter).toEqual({ q: 'group:Mods' });
    expect(searchInput(header).value).toBe('group:Mods');
  });

  test('it keeps the query in the URL', async () => {
    const header = await loadedHeader();

    header.setValue('input[type=search]', 'group:Mods');
    await new Promise((resolve) => setTimeout(resolve, 300));

    expect(new URLSearchParams(window.location.hash.split('?')[1]).get('q')).toBe('group:Mods');
  });

  test('it shows every user filter as a chip', async () => {
    const header = await loadedHeader();

    expect(userGambits().length).toBeGreaterThan(0);
    expect(header.find('.UserListPage-filters .UserListPage-filter')).toHaveLength(userGambits().length);
  });

  test('a filter chip starts that filter in the search', async () => {
    const header = await loadedHeader();

    header.click('.UserListPage-filters .UserListPage-filter');
    header.redraw();

    expect(searchInput(header).value).toBe(userGambits()[0].suggestion().key + ':');
  });

  const lastSeenCell = (attributes: Record<string, unknown>) => {
    const user = app.store.createRecord<User>('users', { id: '1', attributes });
    const column = new UserListPage().columns().get('lastSeen');

    return mq({ view: () => m('div', column.content(user)) });
  };

  test('it shows the last seen time after the join date', () => {
    const columns = new UserListPage()
      .columns()
      .toArray()
      .map((column) => column.itemName);

    expect(columns.indexOf('lastSeen')).toBe(columns.indexOf('joinDate') + 1);

    const cell = lastSeenCell({ lastSeenAt: new Date(Date.now() - 3 * 86400000).toISOString() });

    expect(cell).toHaveElement('time[data-humantime]');
    expect(cell).toContainRaw('3 days ago');
  });

  test('it says so when a user was never seen', () => {
    const cell = lastSeenCell({ lastSeenAt: null });

    expect(cell).not.toHaveElement('time');
    expect(cell).toContainRaw('core.ref.never');
  });

  const sortedPage = async () => {
    const page = await loadedPage();
    const header = mq({ view: () => m('div', page.columnHeader(page.columns().get('lastSeen'), 0)) });

    return { page, header };
  };

  const lastRequest = () => findCalls[findCalls.length - 1][1];
  const sortInUrl = () => new URLSearchParams(window.location.hash.split('?')[1]).get('sort');

  test('a column header sorts ascending, then descending, then not at all', async () => {
    const { header } = await sortedPage();

    expect(lastRequest()).not.toHaveProperty('sort');
    expect(header).toHaveElement('[role=columnheader][aria-sort=none]');

    for (const [sort, direction] of [
      ['lastSeenAt', 'ascending'],
      ['-lastSeenAt', 'descending'],
    ]) {
      header.click('button');
      header.redraw();

      expect(lastRequest().sort).toBe(sort);
      expect(sortInUrl()).toBe(sort);
      expect(header).toHaveElement(`[aria-sort=${direction}]`);
    }

    header.click('button');
    header.redraw();

    expect(lastRequest()).not.toHaveProperty('sort');
    expect(sortInUrl()).toBeNull();
    expect(header).toHaveElement('[aria-sort=none]');
  });

  test('sorting goes back to the first page', async () => {
    routeParams = { page: '3' };

    const { header } = await sortedPage();
    expect(lastRequest().page.offset).toBe(100);

    header.click('button');

    expect(lastRequest().page.offset).toBe(0);
  });

  test('it sorts by the sort in the URL', async () => {
    routeParams = { sort: '-lastSeenAt' };

    const { header } = await sortedPage();

    expect(lastRequest().sort).toBe('-lastSeenAt');
    expect(header).toHaveElement('[aria-sort=descending]');
  });

  test('it ignores a sort in the URL that no column has', async () => {
    routeParams = { sort: '-<img>' };

    await sortedPage();

    expect(lastRequest()).not.toHaveProperty('sort');
    expect(sortInUrl()).toBeNull();
  });

  test('a response to an earlier request does not replace the current one', async () => {
    const { page } = await sortedPage();
    const resolvers: ((users: User[]) => void)[] = [];
    // @ts-ignore
    app.store.find = () => new Promise((resolve) => resolvers.push(resolve));

    const user = (id: string) => app.store.createRecord<User>('users', { id });

    page.toggleSort('lastSeenAt');
    page.goToPage(1);
    resolvers[1]([user('2')]);
    resolvers[0]([user('1')]);
    await flushAsync();

    // @ts-ignore
    expect(page.pageData.map((user) => user.id())).toEqual(['2']);
  });

  test('a column without a sort has a plain header', async () => {
    const { page } = await sortedPage();
    const header = mq({ view: () => m('div', page.columnHeader(page.columns().get('groupBadges'), 0)) });

    expect(header).not.toHaveElement('button');
    expect(header).not.toHaveElement('[aria-sort]');
  });

  test('a failed sort does not leave the page loading, or on the page it was on', async () => {
    routeParams = { page: '3' };
    const { page } = await sortedPage();
    const error = jest.spyOn(console, 'error').mockImplementation(() => {});
    app.store.find = () => Promise.reject(new Error('Failed'));

    page.toggleSort('lastSeenAt');
    await flushAsync();
    error.mockRestore();

    // @ts-ignore
    expect([page.isLoadingPage, page.pageNumber]).toEqual([false, 0]);
  });
});
