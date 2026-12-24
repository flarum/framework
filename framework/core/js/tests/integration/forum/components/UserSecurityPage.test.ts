import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import mq from 'mithril-query';
import app from '../../../../src/forum/app';
import UserSecurityPage from '../../../../src/forum/components/UserSecurityPage';
import PageState from '../../../../src/common/states/PageState';
import UserSecurityPageState from '../../../../src/forum/states/UserSecurityPageState';
import type User from '../../../../src/common/models/User';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

describe('UserSecurityPage', () => {
  /**
   * The member's own page, with their tokens loaded.
   */
  function ownPage(): UserSecurityPage {
    const user = app.store.pushPayload<User>({ data: { type: 'users', id: '2', attributes: { username: 'member' } } } as any);
    app.session.user = user;
    app.forum.pushAttributes({ canCreateAccessToken: true });

    const page = new UserSecurityPage();
    page.user = user;
    page.state.setTokens([]);

    return page;
  }

  test('gives its sections an order that extensions can place theirs within', () => {
    const items = ownPage().settingsItems();

    expect(items.toArray().map((item: any) => item.itemName)).toEqual(['developerTokens', 'sessions', 'globalLogout']);
    expect(items.getPriority('developerTokens')).toBeGreaterThan(items.getPriority('sessions'));
    expect(items.getPriority('sessions')).toBeGreaterThan(items.getPriority('globalLogout'));

    // Something an extension puts between the sessions and logging out everywhere.
    items.add('extensionSection', 'Between', 15);

    expect(items.toArray().map((item: any) => item.itemName)).toEqual(['developerTokens', 'sessions', 'extensionSection', 'globalLogout']);
  });

  test('asks for no tokens once the visitor has gone to another page', async () => {
    app.forum.pushAttributes({ canModerateAccessTokens: true });
    let respond!: (user: unknown) => void;
    const find = jest.spyOn(app.store, 'find').mockReturnValueOnce(new Promise((resolve) => (respond = resolve)) as any);
    jest.spyOn(m.route, 'param').mockReturnValue('someone' as any);

    mq(UserSecurityPage as any, {});
    app.current = new PageState(null);
    respond(app.store.pushPayload({ data: { type: 'users', id: '3', attributes: { username: 'someone', slug: 'someone' } } } as any));
    await new Promise((resolve) => setTimeout(resolve, 10));

    expect(find.mock.calls.map(([type]) => type)).toEqual(['users']);
    app.forum.pushAttributes({ canModerateAccessTokens: false });
    jest.restoreAllMocks();
  });

  test.each([
    ['leaves, asking for no tokens, when the visitor may not moderate this user', false, ['users'], [['/', null, { replace: true }]]],
    ['loads the tokens of a user the visitor may moderate', true, ['users', 'access-tokens', 'access-tokens'], []],
  ])('%s', async (_name, canModerateAccessTokens, requests, redirects) => {
    app.forum.pushAttributes({ canModerateAccessTokens: true });
    app.session.user = app.store.pushPayload<User>({ data: { type: 'users', id: '2', attributes: { username: 'mod', slug: 'mod' } } } as any);
    const other = app.store.pushPayload<User>({
      data: { type: 'users', id: '4', attributes: { username: 'other', slug: 'other', canModerateAccessTokens } },
    } as any);
    jest.spyOn(m.route, 'param').mockReturnValue('other' as any);
    const set = jest.spyOn(m.route, 'set').mockImplementation(() => {});
    const find = jest.spyOn(app.store, 'find').mockImplementation((async (type: string) => (type === 'users' ? other : [])) as any);

    mq(UserSecurityPage as any, {});
    await new Promise((resolve) => setTimeout(resolve, 10));

    expect(find.mock.calls.map(([type]) => type)).toEqual(requests);
    expect(set.mock.calls).toEqual(redirects);

    app.forum.pushAttributes({ canModerateAccessTokens: false });
    jest.restoreAllMocks();
  });

  test('a member without the permission can open their own', async () => {
    const user = app.store.pushPayload<User>({
      data: { type: 'users', id: '6', attributes: { username: 'plain', slug: 'plain', canModerateAccessTokens: false } },
    } as any);
    app.session.user = user;
    app.forum.pushAttributes({ canModerateAccessTokens: false });
    jest.spyOn(m.route, 'param').mockReturnValue('plain' as any);
    const set = jest.spyOn(m.route, 'set').mockImplementation(() => {});
    const find = jest.spyOn(app.store, 'find').mockImplementation((async (type: string) => (type === 'users' ? user : [])) as any);

    mq(UserSecurityPage as any, {});
    await new Promise((resolve) => setTimeout(resolve, 10));

    expect(find.mock.calls.map(([type]) => type)).toEqual(['users', 'access-tokens', 'access-tokens']);
    expect(set).not.toHaveBeenCalled();
    jest.restoreAllMocks();
  });

  test.each([
    [true, true],
    [false, false],
  ])('a profile links to it only when the visitor may moderate that user (%s)', (canModerateAccessTokens, linked) => {
    const page = ownPage();
    app.forum.pushAttributes({ canModerateAccessTokens: true });
    page.user = app.store.pushPayload<User>({
      data: { type: 'users', id: '5', attributes: { username: 'another', slug: 'another', canModerateAccessTokens } },
    } as any);

    expect(page.navItems().has('security')).toBe(linked);
    app.forum.pushAttributes({ canModerateAccessTokens: false });
  });

  describe('when the access tokens fail to load', () => {
    afterEach(() => jest.restoreAllMocks());

    /** Jest fails the test if the rejection goes unhandled. */
    async function failedPage(failing: (filter: any) => boolean) {
      const page = ownPage();
      page.state = new UserSecurityPageState();
      jest
        .spyOn(app.store, 'find')
        .mockImplementation((async (_type: string, { filter }: any) => (failing(filter) ? Promise.reject(new Error('unavailable')) : [])) as any);

      await page.loadTokens();

      return page;
    }

    const render = (page: UserSecurityPage) => mq({ view: () => m('ul', page.settingsItems().toArray()) });

    test.each([
      ['both requests', () => true],
      ['only the sessions', (filter: any) => '-type' in filter],
      ['only the developer tokens', (filter: any) => 'type' in filter],
    ])('%s: both lists say so instead of loading forever or looking empty', async (_name, failing) => {
      const out = render(await failedPage(failing));

      expect(out).not.toHaveElement('.LoadingIndicator');
      expect(out).not.toHaveElement('.AccessTokensList');
      expect(out).toHaveElement('.UserSecurityPage-developerTokens .Placeholder');
      expect(out).toHaveElement('.UserSecurityPage-sessions .Placeholder');
    });

    test('the actions that need the list are off, without claiming there is only this session', async () => {
      const out = render(await failedPage(() => true));

      expect(out).toHaveElement('.UserSecurityPage-developerTokens button[disabled]');
      expect(out).toHaveElement('.UserSecurityPage-sessions button[disabled]');
      expect(out).not.toHaveElement('.UserSecurityPage-sessions span[tabindex]');
    });

    test('the lists show once a later load succeeds', async () => {
      const page = await failedPage(() => true);
      jest.spyOn(app.store, 'find').mockResolvedValue([] as any);

      await page.loadTokens();

      expect(render(page)).not.toHaveElement('.Placeholder');
      expect(render(page)).toHaveElement('.AccessTokensList');
    });

    test('a member who cannot create tokens sees it for their sessions only', async () => {
      const page = await failedPage(() => true);
      app.forum.pushAttributes({ canCreateAccessToken: false });

      expect(page.settingsItems().has('developerTokens')).toBe(false);
      expect(render(page)).toHaveElement('.UserSecurityPage-sessions .Placeholder');
    });
  });

  // Jest fails the test if the rejection goes unhandled.
  test('does not ask for tokens when the profile fails to load', async () => {
    app.forum.pushAttributes({ canModerateAccessTokens: true });
    jest.spyOn(m.route, 'param').mockReturnValue('nobody' as any);
    const find = jest.spyOn(app.store, 'find').mockImplementation((() => Promise.reject(new Error('not found'))) as any);

    const page = mq(UserSecurityPage as any, {});
    await new Promise((resolve) => setTimeout(resolve, 10));
    page.redraw();

    expect(find.mock.calls.map(([type]) => type)).toEqual(['users']);
    expect(page).not.toHaveElement('#page-main .LoadingIndicator');
    expect(page).toHaveElement('.UserPage .Placeholder');

    jest.restoreAllMocks();
  });
});
