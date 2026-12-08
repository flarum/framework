import app from '../app';

/**
 * Patterns compiled so far, keyed by route template (base path included), so
 * each one is built the first time it is needed rather than on every check.
 */
const patterns = new Map<string, RegExp>();

/**
 * Turn a route template into a pattern for a path, with the parameter syntax
 * of Mithril's `pathname/compileTemplate`: `:param` is one path segment,
 * `:param...` the rest of the path, and `:file.:ext` or `:lang-:locale` split
 * a segment. Unlike Mithril, a trailing slash is allowed.
 */
function compile(template: string): RegExp {
  let pattern = patterns.get(template);

  if (!pattern) {
    const source = template.replace(/\/+$/, '').replace(/:([^\/.-]+)(\.{3}|\.(?!\.)|-)?|[\\^$*+?.()|[\]{}]/g, (match, key, extra) => {
      if (key == null) return '\\' + match;
      if (extra === '...') return '.*';
      if (extra === '.') return '[^/]+\\.';

      return '[^/]+' + (extra || '');
    });

    pattern = new RegExp(`^${source}/?$`);
    patterns.set(template, pattern);
  }

  return pattern;
}

/**
 * Whether a forum frontend route renders this path.
 *
 * Paths the forum's frontend has no route for, such as files under `/assets`,
 * the API, the admin panel or routes registered only on the server, return
 * `false`: they need a real request.
 *
 * Routes are read from `app.routes`, extensions' routes included, so call this
 * after the forum has booted.
 *
 * @param path An absolute path on this forum's origin, base path included
 *             (`url.pathname`). A query string or fragment is ignored; a
 *             path that does not start with `/` never matches.
 * @param basePath The path the forum is installed under, for a subfolder
 *                 install; defaults to the forum's own. A trailing slash
 *                 is ignored.
 */
export default function isForumRoute(path: string, basePath: string = app.forum.attribute<string>('basePath') || ''): boolean {
  if (!path.startsWith('/')) return false;

  path = path.replace(/[?#].*$/, '');
  basePath = basePath.replace(/\/+$/, '');

  // mount() moves the default route to `/`, but its own address (`/all`, or
  // whatever the admin chose) still means the home page.
  const defaultRoute = app.forum.attribute<string>('defaultRoute');

  if (defaultRoute && compile(basePath + defaultRoute).test(path)) return true;

  return Object.values(app.routes).some((route) => compile(basePath + route.path).test(path));
}
