import type Discussion from '../../common/models/Discussion';
import type Post from '../../common/models/Post';
export default class PostStreamState {
    /**
     * The number of posts to load per page.
     */
    static loadCount: number;
    /**
     * Whether a post has everything the stream's own requests ask for (its
     * author, who liked it). Kept per post because posts outlive a stream; one
     * that isn't in here counts as complete.
     */
    protected static completeness: WeakMap<Post, boolean>;
    /**
     * Have the stream request these posts when it reaches them, unless it already
     * has: they were only included with something else.
     */
    static markIncluded(posts: Post[]): void;
    /**
     * The discussion to display the post stream for.
     */
    discussion: Discussion;
    /**
     * Whether or not the infinite-scrolling auto-load functionality is
     * disabled.
     */
    paused: boolean;
    /**
     * Whether the page is being held at the post it jumped to while what is
     * around it loads.
     */
    settling: boolean;
    loadPageTimeouts: Record<number, NodeJS.Timeout>;
    pagesLoading: number;
    /**
     * How far, in total, loading pages has scrolled the page to keep the reader's
     * place, so that it isn't mistaken for the reader scrolling.
     */
    scrollAdjustment: number;
    index: number;
    number: number;
    /**
     * The number of posts that are currently visible in the viewport.
     */
    visible: number;
    visibleStart: number;
    visibleEnd: number;
    animateScroll: boolean;
    needsScroll: boolean;
    targetPost: {
        number: number;
    } | {
        index: number;
        reply?: boolean;
        end?: boolean;
    } | null;
    /**
     * The description to render on the scrubber.
     */
    description: string;
    /**
     * When the page is scrolled, goToIndex is called, or the page is loaded,
     * various listeners result in the scrubber being updated with a new
     * position and values. However, if goToNumber is called, the scrubber
     * will not be updated. Accordingly, we add logic to the scrubber's
     * onupdate to update itself, but only when needed, as indicated by this
     * property.
     *
     */
    forceUpdateScrubber: boolean;
    loadPromise: Promise<void> | null;
    /**
     * How many jumps have been made, so that one still loading can tell that
     * another has replaced it.
     */
    protected jumpCount: number;
    loadNext: () => void;
    loadPrevious: () => void;
    constructor(discussion: Discussion, includedPosts?: Post[]);
    /**
     * Update the stream so that it loads and includes the latest posts in the
     * discussion, if the end is being viewed.
     *
     * Note: viewingEnd() tolerates a drift of at most one post, so this is only
     * suitable when the store has gained a single new post since the window was
     * last synced (the live-event case). When several posts land in the store
     * at once — e.g. they were missed while a realtime connection was down —
     * capture viewingEnd() BEFORE pushing the new payloads and call syncEnd()
     * directly instead.
     */
    update(): Promise<void> | Promise<Post[]>;
    /**
     * Load through to the latest post in the discussion, expanding the visible
     * window to the end of the stream. Unlike update(), this places no bound on
     * how far the window has fallen behind — the caller is responsible for
     * ensuring the end was being viewed before the posts being caught up on
     * entered the store.
     */
    syncEnd(): Promise<Post[]>;
    /**
     * Load and scroll up to the first post in the discussion.
     */
    goToFirst(): Promise<void>;
    /**
     * Load and scroll down to the last post in the discussion, or to its end when
     * the reader has already reached it.
     */
    goToLast(): Promise<void>;
    /**
     * Load and scroll to a post with a certain number.
     *
     * @param number The post number to go to. If 'reply', go to the last post and scroll the reply preview into view.
     */
    goToNumber(number: number | 'reply', noAnimation?: boolean): Promise<void>;
    /**
     * Load and scroll to a certain index within the discussion.
     */
    goToIndex(index: number, noAnimation?: boolean): Promise<void>;
    /**
     * A jump whose posts failed to load. The request has shown its own error;
     * the stream stops waiting for the jump, so the reader can scroll and the
     * page that asked for it (such as a discussion still loading) can carry on.
     */
    protected loadFailed(): void;
    /**
     * Load posts near a certain number and show them in place of the stream's
     * current ones. Returns a promise. If the post with the given number is already
     * loaded, the promise will be resolved immediately.
     */
    loadNearNumber(number: number): Promise<void>;
    /**
     * Clear the stream and load posts near a certain index. A page of posts
     * surrounding the given index will be loaded. Returns a promise. If the given
     * index is already loaded, the promise will be resolved immediately.
     */
    loadNearIndex(index: number): Promise<void>;
    /**
     * Show a jump's posts once they load. If another jump has replaced it by
     * then, the stream is the newer one's: neither the posts nor a failure to
     * load them may change it.
     */
    protected showForJump(jump: number, loading: Promise<Post[]>): Promise<void>;
    /**
     * The index the loaded window will start at once `_loadNext()` has unloaded
     * the page two pages back.
     */
    startAfterLoadingNext(): number;
    /**
     * The index the loaded window will end before (exclusive) once
     * `_loadPrevious()` has unloaded the page two pages on.
     */
    endAfterLoadingPrevious(): number;
    /**
     * Load the next page of posts.
     */
    _loadNext(): void;
    /**
     * Load the previous page of posts.
     */
    _loadPrevious(): void;
    /**
     * Load a page of posts into the stream and redraw.
     */
    loadPage(start: number, end: number, backwards?: boolean): void;
    /**
     * Load and inject the specified range of posts into the stream, without
     * clearing it.
     */
    loadRange(start: number, end: number): Promise<Post[]>;
    /**
     * Set up the stream with the given array of posts.
     */
    show(posts: Post[]): void;
    /**
     * Reset the stream so that a specific range of posts is displayed. If a range
     * is not specified, the first page of posts will be displayed.
     */
    reset(start?: number, end?: number): void;
    /**
     * Get the visible page of posts.
     */
    posts(): (Post | null)[];
    protected loadedPost(id: string): Post | null;
    /**
     * Get the total number of posts in the discussion.
     */
    count(): number;
    /**
     * Check whether or not the scrubber should be disabled, i.e. if all of the
     * posts are visible in the viewport.
     */
    disabled(): boolean;
    /**
     * Are we currently viewing the end of the discussion?
     */
    viewingEnd(): boolean;
    /**
     * Make sure that the given index is not outside of the possible range of
     * indexes in the discussion.
     */
    sanitizeIndex(index: number): number;
}
