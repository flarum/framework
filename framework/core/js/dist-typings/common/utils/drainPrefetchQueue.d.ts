import type ItemList from './ItemList';
/**
 * Warm the app's registered prefetch chunks in the background, once the browser
 * is idle.
 *
 * Loaders run one at a time, each waiting for the next idle period, so that
 * prefetching never competes with rendering or user interaction. Failures are
 * swallowed: a prefetch is a best-effort optimisation, and the real `import()`
 * on navigation will surface any genuine load error. The loading indicator
 * stays hidden too, unless the reader asks for a chunk while it loads.
 *
 * @see Application.prefetch
 * @see IChunkRegistry.inBackground
 */
export default function drainPrefetchQueue(prefetch: ItemList<() => Promise<unknown>>): void;
