/**
 * A post's body is rendered HTML, which `overrideLinks` doesn't reach. The
 * listener captures, to set the target before anything that follows links
 * within the app (`flarum/mentions`, core's `routeInternalLinks`) reads it.
 */
export default function openPostLinksInNewTab(): void {
  document.addEventListener(
    'click',
    (e) => {
      const link = (e.target as Element).closest<HTMLAnchorElement>('.Post-body a[href]');

      if (!link || !/^https?:$/.test(link.protocol) || link.getAttribute('href')!.startsWith('#')) return;

      link.target = '_blank';
    },
    true
  );
}
