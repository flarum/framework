import app from '../app';

const escapeRegExp = (text: string) => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/**
 * Patterns compiled so far, keyed by route template (base path included), so
 * each one is built the first time it is needed rather than on every check.
 */
const patterns = new Map<string, RegExp>();

/**
 * Turn a route template into a pattern for a path. In Mithril's route syntax,
 * `:param` is one path segment and `:param...` is the rest of the path.
 */
function compile(template: string): RegExp {
  let pattern = patterns.get(template);

  if (!pattern) {
    const segments = template
      .replace(/\/+$/, '')
      .split('/')
      .map((segment) => (segment.startsWith(':') ? (segment.endsWith('...') ? '.*' : '[^/]+') : escapeRegExp(segment)));

    pattern = new RegExp(`^${segments.join('/')}/?$`);
    patterns.set(template, pattern);
  }

  return pattern;
}

/**
 * Whether a forum frontend route renders this path, so a link to it can be
 * followed with `m.route.set()` instead of a full page load.
 *
 * Paths the forum's frontend has no route for, such as files under `/assets`,
 * the API, the admin panel or routes registered only on the server, return
 * `false`: they need a real request.
 *
 * Routes are read from `app.routes`, extensions' routes included, so call this
 * after the forum has booted.
 *
 * @param path An absolute path on this forum's origin, base path included
 *             (`url.pathname`). A query string or fragment is ignored.
 * @param basePath The path the forum is installed under, for a subfolder
 *                 install; defaults to the forum's own.
 */
export default function isForumRoute(path: string, basePath: string = app.forum.attribute<string>('basePath') || ''): boolean {
  path = path.replace(/[?#].*$/, '');

  // mount() moves the default route to `/`, but its own address (`/all`, or
  // whatever the admin chose) still means the home page.
  const defaultRoute = app.forum.attribute<string>('defaultRoute');

  if (defaultRoute && compile(basePath + defaultRoute).test(path)) return true;

  return Object.values(app.routes).some((route) => compile(basePath + route.path).test(path));
}
