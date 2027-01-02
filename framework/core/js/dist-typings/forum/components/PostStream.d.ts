/**
 * The `PostStream` component displays an infinitely-scrollable wall of posts in
 * a discussion. Posts that have not loaded will be displayed as placeholders.
 *
 * ### Attrs
 *
 * - `discussion`
 * - `stream`
 * - `targetPost`
 * - `onPositionChange`
 */
export default class PostStream extends Component<import("../../common/Component").ComponentAttrs, undefined> {
    constructor();
    oninit(vnode: any): void;
    discussion: any;
    stream: any;
    scrollListener: ScrollListener | undefined;
    lastScrollTop: number | undefined;
    lastScrollAdjustment: any;
    scrollDirection: number | undefined;
    /**
     * The height each rendered placeholder was first given, by post ID, so
     * that it doesn't resize on screen before its post arrives.
     */
    placeholderHeights: {} | undefined;
    view(): JSX.Element;
    /**
     * The median height of the posts on the page, or 0 before any has rendered.
     * The median, so that one very tall post doesn't inflate every placeholder.
     *
     * @returns {number}
     */
    estimatePostHeight(): number;
    /**
     * @returns {ItemList<import('mithril').Children>}
     */
    afterFirstPostItems(): ItemList<import("mithril").Children>;
    /**
     * Items to render after any one post in the stream.
     *
     * Called once per loaded post, so the item list must be built from the
     * arguments rather than from state: returning the same content for every
     * post renders it after every post.
     *
     * @param {import('../../common/models/Post').default} post
     * @param {number} index The post's index in the discussion, not in the
     *                       loaded page -- the same number as `data-index`.
     * @returns {ItemList<import('mithril').Children>}
     */
    afterPostItems(post: import("../../common/models/Post").default, index: number): ItemList<import("mithril").Children>;
    /**
     * Items rendered after the last post, only while the last post is within
     * the loaded window. Includes the reply placeholder as `reply` at priority
     * -100 for guests and users who can reply, so check `has('reply')` before
     * moving it. Each item must have a `key`: they render among the stream's
     * keyed posts.
     *
     * @returns {ItemList<import('mithril').Children>}
     */
    endItems(): ItemList<import("mithril").Children>;
    onupdate(vnode: any): void;
    oncreate(vnode: any): void;
    onremove(vnode: any): void;
    /**
     * Start scrolling, if appropriate, to a newly-targeted post.
     */
    triggerScroll(): void;
    /**
     *
     * @param {number} top
     */
    onscroll(top?: number): void;
    calculatePositionTimeout: NodeJS.Timeout | undefined;
    /**
     * Load the next or previous page once that end of the stream comes near the
     * viewport.
     *
     * @param {number} top
     * @param {number} direction Which way the reader is scrolling (1 down, -1 up,
     *                           0 neither); pages that way load several viewports early.
     */
    loadPostsIfNeeded(top?: number, direction?: number): void;
    updateScrubber(top?: number): void;
    /**
     * Compute which post numbers are currently visible in the viewport, without
     * emitting anything. Pure calculation.
     *
     * @param {number} top
     * @returns {{ startNumber: number|undefined, endNumber: number|undefined }}
     */
    computeVisiblePosition(top?: number): {
        startNumber: number | undefined;
        endNumber: number | undefined;
    };
    /**
     * Resolve a definitive post number from the current settling target. It is
     * emitted in place of the viewport's post when the DOM scan finds no loaded
     * post, or when the page ends before the target could reach the top.
     *
     * Returns undefined when no number can be determined (placeholder targets,
     * reply targets) — callers then keep the viewport's post, if any.
     *
     * @returns {number|undefined}
     */
    resolveTargetStartNumber(): number | undefined;
    /**
     * Emit a position update to the host page. Single path to call onPositionChange.
     *
     * @param {number} startNumber
     * @param {number|undefined} endNumber
     */
    emitPosition(startNumber: number, endNumber: number | undefined): void;
    /**
     * Work out which posts (by number) are currently visible in the viewport, and
     * fire an event with the information.
     *
     * @param {number} top
     * @param {{ fallbackToTarget?: boolean }} options
     *   When `fallbackToTarget` is true and the DOM scan finds no loaded post with
     *   a `data-number`, the settling target's post number is used as the start.
     *   This allows an immediate URL emit right after a programmatic scroll lands,
     *   before async content has finished loading.
     */
    calculatePosition(top?: number, { fallbackToTarget }?: {
        fallbackToTarget?: boolean;
    }): void;
    /**
     * Get the distance from the top of the viewport to the point at which we
     * would consider a post to be the first one visible.
     *
     * @return {number}
     */
    getMarginTop(): number;
    /**
     * Scroll down to a certain post by number and 'flash' it.
     *
     * @param {number} number
     * @param {boolean} animate
     * @return {JQueryDeferred}
     */
    scrollToNumber(number: number, animate: boolean): JQueryDeferred<any>;
    /**
     * Scroll down to a certain post by index.
     *
     * @param {number} index
     * @param {boolean} animate
     * @param {boolean} reply Whether or not to scroll to the reply placeholder.
     * @param {boolean} [end] Whether to scroll to the post's end rather than its top.
     * @return {JQueryDeferred}
     */
    scrollToIndex(index: number, animate: boolean, reply: boolean, end?: boolean): JQueryDeferred<any>;
    /**
     * The item that reply navigation scrolls to: the reply placeholder, or the
     * last post when an extension has removed it.
     *
     * The placeholder is found by its `data-index`, one past the last post's,
     * because extensions may render items below it.
     *
     * @return {JQuery}
     */
    $replyItem(): JQuery;
    /**
     * The scroll position that lines the bottom of the reply item up with the
     * top of the composer.
     *
     * @param {JQuery} $item
     * @return {number}
     */
    replyScrollTop($item: JQuery): number;
    /**
     * The scroll position that lines the end of a post up with the bottom of the
     * viewport, or with the top of an open composer. It is the current position
     * when the reader is already past that.
     *
     * @param {JQuery} $item
     * @return {number}
     */
    endScrollTop($item: JQuery): number;
    /**
     * Scroll the page, and have it stay there once an open modal is closed.
     *
     * @param {number} top
     */
    scrollPage(top: number): void;
    /**
     * Scroll down to the given post.
     *
     * @param {JQuery} $item
     * @param {boolean} animate
     * @param {boolean} force Whether or not to force scrolling to the item, even
     *     if it is already in the viewport.
     * @param {boolean} reply Whether or not to scroll to the reply placeholder.
     * @param {boolean} [end] Whether to scroll to the post's end rather than its top.
     * @return {JQueryDeferred}
     */
    scrollToItem($item: JQuery, animate: boolean, force: boolean, reply: boolean, end?: boolean): JQueryDeferred<any>;
    /**
     * Set up a ResizeObserver that watches `.PostStream-item` elements for size
     * changes. During the "settling" phase (after a programmatic scroll), any
     * observed resize triggers an immediate re-scroll to the target post so the
     * viewport stays locked on it while asynchronous content loads.
     */
    setupScrollAnchoring(): void;
    settling: boolean | undefined;
    settlingTarget: {
        number: number;
    } | {
        index: number;
        reply?: boolean;
        end?: boolean;
    } | null | undefined;
    settlingStabilityTimer: NodeJS.Timeout | null | undefined;
    settlingHardTimer: NodeJS.Timeout | null | undefined;
    observedElements: Set<any> | null | undefined;
    resizeObserver: ResizeObserver | null | undefined;
    /**
     * Re-scroll to the locked target post. Uses the same offset logic as
     * scrollToItem's post-load adjustment. Called synchronously from the
     * ResizeObserver callback so the correction is applied before the browser
     * paints, preventing visible flicker.
     */
    reScrollToTarget(): void;
    /**
     * The item that settling keeps in place; empty while it isn't rendered.
     *
     * @return {JQuery|undefined}
     */
    $settlingTargetItem(): JQuery | undefined;
    /**
     * The scroll position that puts the settling target's item in place: for a
     * post, its top, even when the jump went to its end.
     *
     * @param {JQuery} $item
     * @return {number}
     */
    targetScrollTop($item: JQuery): number;
    /**
     * Whether the page ends before the settling target's post could reach the
     * top of the viewport, leaving it in view below posts it was jumped past.
     *
     * @param {number} top
     * @return {boolean}
     */
    isTargetBelowPageEnd(top: number): boolean;
    /**
     * Begin settling mode for the given target. Fully tears down any in-progress
     * settling first to avoid listener and timer leaks on consecutive jumps, then
     * arms fresh listeners and timers.
     *
     * @param {{ number: number }|{ index: number, reply?: boolean, end?: boolean }} target
     */
    beginSettling(target: {
        number: number;
    } | {
        index: number;
        reply?: boolean;
        end?: boolean;
    }): void;
    /**
     * Register global event listeners that end settling when the user takes
     * control (scrolling, touching, or pressing a key).
     */
    startSettlingListeners(): void;
    _onUserInteraction: (() => void) | null | undefined;
    /**
     * Remove the user-interaction listeners registered by startSettlingListeners.
     */
    stopSettlingListeners(): void;
    /**
     * Reset (or start) the stability timer. If no ResizeObserver callback fires
     * within 3 seconds, we consider the layout stable and exit settling.
     */
    resetStabilityTimer(): void;
    /**
     * Exit settling mode: stop watching for layout shifts, remove listeners,
     * clear timers, and optionally update the URL/scrubber to match the final viewport.
     *
     * @param {{ updatePosition?: boolean }} options
     *   `updatePosition` defaults to `true` (normal end-of-settling reconciliation).
     *   Pass `false` when called from the unmount path so no stale history entry is
     *   written after the user has already navigated away.
     */
    endSettling({ updatePosition }?: {
        updatePosition?: boolean;
    }): void;
    /**
     * Observe any newly-rendered `.PostStream-item` elements that are not yet
     * tracked. Called on every `onupdate` to pick up items added by infinite
     * scroll or lazy loading.
     */
    observeNewPostItems(): void;
    /**
     * Disconnect the ResizeObserver, end settling mode, and release tracked data.
     * Called from `onremove` to prevent memory leaks.
     *
     * Passes `updatePosition: false` to endSettling so that no history entry is
     * written after the user has already navigated away from this discussion.
     */
    cleanupScrollAnchoring(): void;
    /**
     * 'Flash' the given post, drawing the user's attention to it.
     *
     * @param {JQuery} $item
     */
    flashItem($item: JQuery): void;
}
import Component from '../../common/Component';
import ScrollListener from '../../common/utils/ScrollListener';
import ItemList from '../../common/utils/ItemList';
