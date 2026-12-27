import PaginatedListState, { Page, PaginatedListParams, PaginatedListRequestParams, type SortMap } from '../../common/states/PaginatedListState';
import Discussion from '../../common/models/Discussion';
import { ApiResponsePlural } from '../../common/Store';
import EventEmitter from '../../common/utils/EventEmitter';
export interface DiscussionListParams extends PaginatedListParams {
    sort?: string;
}
export default class DiscussionListState<P extends DiscussionListParams = DiscussionListParams> extends PaginatedListState<Discussion, P> {
    protected extraDiscussions: Discussion[];
    /**
     * The ids of the discussions that stay above any new activity. Recorded when
     * the list is loaded or added to, not worked out on every render: reading a
     * pinned discussion can unpin it, and rows shouldn't move under the reader.
     */
    protected pinnedIds: Set<string>;
    protected eventEmitter: EventEmitter;
    protected deletionListener: (discussion: Discussion) => void;
    constructor(params: P, page?: number);
    /**
     * Stop listening for discussion deletions, so a list that is no longer used
     * can be garbage-collected. Call it when dropping a list state created per
     * page or per mount; `app.discussions` lives for the whole session.
     */
    destroy(): void;
    get type(): string;
    requestParams(): PaginatedListRequestParams;
    protected loadPage(page?: number): Promise<ApiResponsePlural<Discussion>>;
    clear(): void;
    protected parseResults(page: number, results: ApiResponsePlural<Discussion>): void;
    protected recordPinned(): void;
    /**
     * Whether the API lists a discussion at the top of this list whatever its
     * latest activity. Nothing is in core: an extension that pins discussions on
     * the server overrides this to match, so that new activity goes below them.
     */
    isPinned(discussion: Discussion): boolean;
    /**
     * Get a map of sort keys (which appear in the URL, and are used for
     * translation) to the API sort value that they represent.
     */
    sortMap(): SortMap;
    removeDiscussion(discussion: Discussion): void;
    deleteDiscussion(discussion: Discussion): void;
    /**
     * Add a discussion to the top of the list, below any pinned ones unless it is
     * pinned too. Takes it off every other list; see `moveToTop()`.
     */
    addDiscussion(discussion: Discussion): void;
    /**
     * What `addDiscussion()` does, within this list only.
     */
    moveToTop(discussion: Discussion): void;
    protected putOnTop(discussion: Discussion): void;
    /**
     * Whether a discussion is already where `moveToTop()` would put it.
     */
    isAtTop(discussion: Discussion): boolean;
    /**
     * Reconcile the realtime additions after a background revalidation.
     *
     * `refresh()` empties `extraDiscussions`, because it routes through
     * `clear()`. `revalidate()` deliberately does not clear anything before it
     * asks the API, so a discussion realtime added can be in the new `pages` too.
     * Its added copy goes, or it would stay at the top whatever the API's order.
     *
     * Only the ids the new pages actually contain are dropped. A revalidation
     * that failed resolves rather than rejecting and leaves `pages` untouched,
     * so clearing unconditionally would take realtime's additions off a list
     * that was never reloaded.
     */
    revalidate(): Promise<void>;
    protected getAllItems(): Discussion[];
    getPages(): Page<Discussion>[];
    /**
     * The filters the list is currently showing results for, as the API takes
     * them: `q` run through the gambits and folded into `filter` — the same
     * parsing `Store.find()` does before a `GET` — and whatever extensions add
     * — the tag of a tag page, say — already in place, since this is the same
     * thing `requestParams()` asks the API for.
     *
     * Gambits like `tag:x` or `is:unread` only take effect for a `GET` today,
     * applied client-side on the way out in `Store.find()`; the server never
     * parses `q`. Anything sent `q` as-is — `markAllAsRead()`'s `POST`, and the
     * confirmation text this feeds `IndexPage` — would otherwise run a fulltext
     * search for the literal gambit text instead of the filter it stands for.
     *
     * Filters that single nothing out are left off, so a list showing every
     * discussion is recognisable as one however it was arrived at.
     */
    activeFilters(): Record<string, any>;
    /**
     * Whether marking this list read covers every discussion the user can see.
     *
     * True for an unfiltered list, and also for one filtered to nothing but
     * `unread` — that is every unread discussion, which is the same set the
     * unfiltered list marks read. The server records both as the single
     * `markedAllAsReadAt` timestamp rather than a row per discussion, so the
     * client treats them the same: it refetches the user for the server's
     * timestamp, and `IndexPage` offers the "all discussions" confirmation.
     */
    marksEverythingAsRead(): boolean;
    /**
     * Mark the discussions in this list as read.
     *
     * The API is given the filters the list was fetched with, so a filtered list
     * only marks its own discussions read rather than the whole forum. With no
     * filters it is every discussion, which the server still records as one
     * timestamp on the user instead of a row per discussion.
     */
    markAllAsRead(): Promise<void>;
}
