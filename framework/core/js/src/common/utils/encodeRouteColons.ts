/**
 * Keep literal colons in a resolved URL from being read as route parameters by Mithril.
 */
export default function encodeRouteColons(url: string): string {
  return url.replace(/:|%3a/gi, '%3A');
}
