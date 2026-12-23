import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from '../../../../src/forum/app';
import SettingsPage from '../../../../src/forum/components/SettingsPage';
import type User from '../../../../src/common/models/User';
import mq from 'mithril-query';
import m from 'mithril';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

let redirects: { path: string; options: any }[];
let originalRoute: typeof m.route;

beforeEach(() => {
  redirects = [];
  originalRoute = m.route;

  // @ts-expect-error a stand-in for the router, which these tests don't mount
  m.route = Object.assign((() => {}) as any, originalRoute, {
    set: (path: string, _params?: unknown, options?: unknown) => redirects.push({ path, options }),
    param: () => undefined,
  });

  app.forum.data.attributes!.basePath = '';
});

afterEach(() => {
  m.route = originalRoute;
  app.session.user = null;
});

describe('SettingsPage', () => {
  // A guest reaches it by following a link to /settings; the server answers a
  // page load of it with 401.
  it('sends a guest to the home page instead of throwing', () => {
    app.session.user = null;

    expect(() => mq(SettingsPage)).not.toThrow();
    expect(redirects).toEqual([{ path: '/', options: { replace: true } }]);
  });

  it('sends a guest to the home page of a forum in a subfolder', () => {
    app.session.user = null;
    app.forum.data.attributes!.basePath = '/forum';

    mq(SettingsPage);

    expect(redirects).toEqual([{ path: '/forum/', options: { replace: true } }]);
  });

  it("shows a member's settings", () => {
    app.session.user = app.store.pushPayload<User>({
      data: { type: 'users', id: '2', attributes: { username: 'member', displayName: 'Member', preferences: {} } },
    } as any);

    // Mounted in full, the affixed sidebar measures itself, which jsdom can't.
    const page = new SettingsPage();
    page.oninit({ attrs: {} } as any);

    expect(redirects).toEqual([]);
    expect(page.user).toBe(app.session.user);
  });

  describe('colour schemes', () => {
    const schemes = (page: SettingsPage): Record<string, any> =>
      Object.fromEntries(Object.entries(page.colorSchemeItems().toObject()).map(([id, item]: any) => [id, item.content.attrs]));

    let page: SettingsPage;

    beforeEach(() => {
      app.forum.pushAttributes({ colorScheme: 'light', allowUserColorScheme: true, disabledColorSchemes: ['dark-hc'] });
      app.colorScheme = 'light';
      page = new SettingsPage();
      page.user = { savePreferences: jest.fn(() => Promise.resolve()) } as any;
    });

    it('offers what the forum has not turned off, and marks the one in use', () => {
      const offered = schemes(page);

      expect(Object.keys(offered)).toEqual(['auto', 'light', 'dark', 'light-hc']);
      expect(Object.keys(offered).filter((id) => offered[id].selected)).toEqual(['light']);
    });

    it('saves a choice to follow the system apart from no choice', () => {
      schemes(page).auto.onclick();

      expect(page.user!.savePreferences).toHaveBeenCalledWith({ colorScheme: 'system' });
    });
  });
});
