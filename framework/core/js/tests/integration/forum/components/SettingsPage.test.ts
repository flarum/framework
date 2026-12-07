import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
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
});
