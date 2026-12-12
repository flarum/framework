import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import isForumRoute from '../../../../src/forum/utils/isForumRoute';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

let indexPath: string;
let postsPath: string;
let defaultRoute: unknown;

beforeEach(() => {
  indexPath = app.routes.index.path;
  postsPath = app.routes.posts.path;
  defaultRoute = app.forum.data.attributes!.defaultRoute;

  // As mount() leaves them: the default route served from the home page.
  app.routes.index.path = '/';
  app.forum.data.attributes!.defaultRoute = '/all';
  app.forum.data.attributes!.basePath = '';
});

afterEach(() => {
  app.routes.index.path = indexPath;
  app.routes.posts.path = postsPath;
  app.forum.data.attributes!.defaultRoute = defaultRoute;
  delete app.routes.custom;
});

describe('isForumRoute', () => {
  it('matches a parameter segment', () => {
    expect(isForumRoute('/d/123-the-slug')).toBe(true);
    expect(isForumRoute('/d/123-the-slug/4')).toBe(true);
    expect(isForumRoute('/u/admin')).toBe(true);
  });

  it('does not let a parameter segment span more than one segment', () => {
    expect(isForumRoute('/u/admin/unknown/extra')).toBe(false);
  });

  it('matches the rest of the path with a rest segment', () => {
    app.routes.custom = { ...app.routes.settings, path: '/pages/:path...' };

    expect(isForumRoute('/pages/about')).toBe(true);
    expect(isForumRoute('/pages/docs/getting-started')).toBe(true);
    expect(isForumRoute('/other/about')).toBe(false);
  });

  it('splits a segment the way Mithril does', () => {
    app.routes.custom = { ...app.routes.settings, path: '/reports/:file.:ext' };

    expect(isForumRoute('/reports/monthly.pdf')).toBe(true);
    expect(isForumRoute('/reports/monthly')).toBe(false);

    app.routes.custom = { ...app.routes.settings, path: '/docs/:lang-:locale' };

    expect(isForumRoute('/docs/en-gb')).toBe(true);
    expect(isForumRoute('/docs/en')).toBe(false);
  });

  it('escapes literal text in a route', () => {
    app.routes.custom = { ...app.routes.settings, path: '/feed.json' };

    expect(isForumRoute('/feed.json')).toBe(true);
    expect(isForumRoute('/feedxjson')).toBe(false);
  });

  it.each(['', '#faq', '?page=2', 'd/1', 'https://example.com/d/1', '//example.com/d/1'])('does not match %j, which is not a path', (path) => {
    expect(isForumRoute(path)).toBe(false);
  });

  it('allows a trailing slash', () => {
    expect(isForumRoute('/settings/')).toBe(true);
    expect(isForumRoute('/d/123/')).toBe(true);
  });

  it('ignores a query string and fragment', () => {
    expect(isForumRoute('/d/123?foo=bar#post-4')).toBe(true);
    expect(isForumRoute('/?sort=latest')).toBe(true);
  });

  it('matches the home page', () => {
    expect(isForumRoute('/')).toBe(true);
  });

  it('matches the address of the default route, which mount() moved to the home page', () => {
    expect(isForumRoute('/all')).toBe(true);

    // As mount() leaves a forum whose default route is the posts page.
    app.forum.data.attributes!.defaultRoute = '/posts';
    app.routes.posts.path = '/';
    app.routes.index.path = '/all';

    expect(isForumRoute('/posts')).toBe(true);
  });

  it('matches the address of a default route reached through a parameter', () => {
    app.routes.custom = { ...app.routes.settings, path: '/t/:tags' };
    app.forum.data.attributes!.defaultRoute = '/t/general';

    expect(isForumRoute('/t/general')).toBe(true);
    expect(isForumRoute('/t/other')).toBe(true);
  });

  it.each(['/assets/files/report.pdf', '/assets/x.pdf', '/admin', '/api/discussions/1', '/atom', '/auth/github', '/somewhere/else'])(
    'does not match %s, which needs a real request',
    (path) => {
      expect(isForumRoute(path)).toBe(false);
    }
  );

  it('matches a route an extension registered', () => {
    app.routes.custom = { ...app.routes.settings, path: '/t/:tags' };

    expect(isForumRoute('/t/general')).toBe(true);
    expect(isForumRoute('/t/general/extra')).toBe(false);
  });

  describe('on a forum installed in a subfolder', () => {
    beforeEach(() => {
      app.forum.data.attributes!.basePath = '/forum';
    });

    it("uses the forum's base path by default", () => {
      expect(isForumRoute('/forum/d/123-the-slug')).toBe(true);
      expect(isForumRoute('/forum/u/admin/discussions')).toBe(true);
      expect(isForumRoute('/forum')).toBe(true);
      expect(isForumRoute('/forum/')).toBe(true);
      expect(isForumRoute('/forum/all')).toBe(true);
    });

    it('does not match a path without the base path, or outside it', () => {
      expect(isForumRoute('/d/123-the-slug')).toBe(false);
      expect(isForumRoute('/')).toBe(false);
      expect(isForumRoute('/elsewhere/d/123')).toBe(false);
    });

    it('does not match a path under the base path that has no route', () => {
      expect(isForumRoute('/forum/assets/files/report.pdf')).toBe(false);
      expect(isForumRoute('/forum/admin')).toBe(false);
    });

    it('takes an explicit base path instead', () => {
      expect(isForumRoute('/community/d/1', '/community')).toBe(true);
      expect(isForumRoute('/forum/d/1', '/community')).toBe(false);
      expect(isForumRoute('/d/1', '')).toBe(true);
    });

    it('ignores a trailing slash on an explicit base path', () => {
      expect(isForumRoute('/community/d/1', '/community/')).toBe(true);
      expect(isForumRoute('/community', '/community/')).toBe(true);
    });
  });
});
