/**
 * A post's body is rendered HTML, which `overrideLinks` doesn't reach. The
 * listener captures, to set the target before anything that follows links
 * within the app (`flarum/mentions`, core's `routeInternalLinks`) reads it.
 */
export default function openPostLinksInNewTab(): void;
