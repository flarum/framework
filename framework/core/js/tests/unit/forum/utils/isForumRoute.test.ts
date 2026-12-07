import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import isForumRoute from '../../../../src/forum/utils/isForumRoute';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

let indexPath: string;
let defaultRoute: unknown;

beforeEach(() => {
  indexPath = app.routes.index.path;
  defaultRoute = app.forum.data.attributes!.defaultRoute;

  // As mount() leaves them: the default route served from the home page.
  app.routes.index.path = '/';
  app.forum.data.attributes!.defaultRoute = '/all';
  app.forum.data.attributes!.basePath = '';
});

afterEach(() => {
  app.routes.index.path = indexPath;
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

    app.forum.data.attributes!.defaultRoute = '/posts';

    expect(isForumRoute('/posts')).toBe(true);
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
  });
});
