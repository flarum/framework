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
export default function isForumRoute(path: string, basePath?: string): boolean;
