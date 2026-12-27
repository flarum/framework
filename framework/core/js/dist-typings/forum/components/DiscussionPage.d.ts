import type Mithril from 'mithril';
import Page, { IPageAttrs } from '../../common/components/Page';
import ItemList from '../../common/utils/ItemList';
import PostStreamState from '../states/PostStreamState';
import Discussion from '../../common/models/Discussion';
import Post from '../../common/models/Post';
import { ApiResponseSingle } from '../../common/Store';
export interface IDiscussionPageAttrs extends IPageAttrs {
    id: string;
    near?: number;
}
/**
 * The `DiscussionPage` component displays a whole discussion page, including
 * the discussion list pane, the hero, the posts, and the sidebar.
 */
export default class DiscussionPage<CustomAttrs extends IDiscussionPageAttrs = IDiscussionPageAttrs> extends Page<CustomAttrs> {
    protected loading: boolean;
    protected PostStream: any;
    protected PostStreamScrubber: any;
    /**
     * The discussion that is being viewed.
     */
    protected discussion: Discussion | null;
    /**
     * What loading the discussion failed with, if it failed. The page shows it
     * in place of the discussion.
     */
    protected loadError: unknown;
    /**
     * A public API for interacting with the post stream.
     */
    protected stream: PostStreamState | null;
    /**
     * The number of the first post that is currently visible in the viewport.
     */
    protected near: number;
    /**
     * The window of posts obtained without the post stream having to request
     * one — prefetched in parallel with the discussion, or embedded in the
     * server-preloaded document — pending consumption by show(). Stashed on the
     * instance rather than only threaded through show()'s arguments, so an
     * extension override of show() that forwards just the discussion (a common
     * mistake) cannot silently drop the window and force a redundant request.
     */
    protected pendingPostWindow: Post[];
    protected useBrowserScrollRestoration: boolean;
    oninit(vnode: Mithril.Vnode<CustomAttrs, this>): void;
    onremove(vnode: Mithril.VnodeDOM<CustomAttrs, this>): void;
    view(): JSX.Element;
    /**
     * Function that renders the `sidebarItems` ItemList.
     */
    sidebar(): Mithril.Children;
    /**
     * Renders the discussion's hero.
     */
    hero(): Mithril.Children;
    /**
     * Load the discussion from the API or use the preloaded one.
     */
    load(): void;
    /**
     * Fetch the near-window of posts in parallel with the discussion request.
     *
     * This mirrors the request PostStreamState.loadNearNumber() would make
     * serially after the discussion arrives; with the window already loaded,
     * the stream finds its target post and makes no request of its own. Only
     * possible when the discussion is already in the store (in-app navigation —
     * exactly the case users notice), because the posts filter needs the ID and
     * the route only carries a slug. Returns null to keep the serial flow when
     * the discussion is unknown or the target is the reply placeholder. Failures
     * are swallowed: the discussion request owns error handling, and the stream
     * falls back to loading its own window.
     */
    protected prefetchPosts(): Promise<Post[]> | null;
    /**
     * Get the parameters that should be passed in the API request to get the
     * discussion.
     */
    requestParams(): Record<string, unknown>;
    /**
     * Initialize the component to display the given discussion.
     */
    show(discussion: ApiResponseSingle<Discussion>, preloadedPosts?: Post[]): void;
    /**
     * Extract the page of posts that was embedded in the server-preloaded
     * discussion document, so the post stream can render without re-fetching
     * the same posts via the API.
     *
     * On the initial page load, Content\Discussion embeds the requested page of
     * posts in the preloaded document (for a post link, the page that contains
     * the post; it needs them for the noscript content anyway), and `preloadedApiDocument()` has already pushed them into
     * the store by the time this runs. `pagePostIds` (the document's) tell that page
     * from posts that other relationships included, which can be next to it or
     * a longer run. Returns the page's longest run of posts that is contiguous in
     * stream order, as a gap would corrupt the visible window (#4137).
     */
    preloadedNearPage(discussion: ApiResponseSingle<Discussion>, pagePostIds?: string[]): Post[];
    /**
     * Tell the stream which of the document's posts aren't from its page of posts.
     */
    protected markIncludedPosts(discussion: ApiResponseSingle<Discussion>): void;
    /**
     * Build an item list for the contents of the sidebar.
     */
    sidebarItems(): ItemList<Mithril.Children>;
    /**
     * When the posts that are visible in the post stream change (i.e. the user
     * scrolls up or down), then we update the URL and mark the posts as read.
     *
     * URL and history writes are skipped when startNumber hasn't changed from the
     * last known position — this prevents double history churn from the immediate
     * post-scroll emit and the subsequent settle-end reconciliation both resolving
     * to the same post. Read-state saves are intentionally independent of this
     * guard and use their own endNumber condition.
     */
    positionChanged(startNumber: number, endNumber: number): void;
}
