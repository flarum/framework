import app from '../../forum/app';
import PaginatedListState, { Page, PaginatedListParams, PaginatedListRequestParams, type SortMap } from '../../common/states/PaginatedListState';
import Discussion from '../../common/models/Discussion';
import { ApiResponsePlural } from '../../common/Store';
import EventEmitter from '../../common/utils/EventEmitter';

export interface DiscussionListParams extends PaginatedListParams {
  sort?: string;
}

const globalEventEmitter = new EventEmitter();

export default class DiscussionListState<P extends DiscussionListParams = DiscussionListParams> extends PaginatedListState<Discussion, P> {
  protected extraDiscussions: Discussion[] = [];

  /**
   * The ids of the discussions that stay above any new activity. Recorded when
   * the list is loaded or added to, not worked out on every render: reading a
   * pinned discussion can unpin it, and rows shouldn't move under the reader.
   */
  protected pinnedIds: Set<string> = new Set();

  protected eventEmitter: EventEmitter;
  protected deletionListener: (discussion: Discussion) => void;

  constructor(params: P, page: number = 1) {
    super(params, page, null);

    this.deletionListener = this.deleteDiscussion.bind(this);
    this.eventEmitter = globalEventEmitter.on('discussion.deleted', this.deletionListener);
  }

  /**
   * Stop listening for discussion deletions, so a list that is no longer used
   * can be garbage-collected. Call it when dropping a list state created per
   * page or per mount; `app.discussions` lives for the whole session.
   */
  destroy(): void {
    globalEventEmitter.off('discussion.deleted', this.deletionListener);
  }

  get type(): string {
    return 'discussions';
  }

  requestParams(): PaginatedListRequestParams {
    // `filter` is cloned so extenders mutating it don't write back into
    // `this.params.filter` — that leak trips `paramsChanged()` on the next
    // mount and wipes the paginated cache (see #4583).
    const params = {
      include: ['user', 'lastPostedUser'],
      // Discussion lists show no total, and counting every discussion the
      // actor can see can cost more than the page itself.
      page: { total: 0 },
      filter: { ...this.params.filter },
      sort: this.currentSort(),
    };

    if (this.params.q) {
      params.filter.q = this.params.q;
      params.include.push('mostRelevantPost', 'mostRelevantPost.user');
    }

    return params;
  }

  protected loadPage(page: number = 1): Promise<ApiResponsePlural<Discussion>> {
    const preloadedDiscussions = app.preloadedApiDocument<Discussion[]>();

    if (preloadedDiscussions) {
      this.pageSize =
        preloadedDiscussions.payload.meta?.page?.limit || preloadedDiscussions.payload.meta?.perPage || DiscussionListState.DEFAULT_PAGE_SIZE;

      // The server preloads `?q=` as a plain text search, because gambits are
      // parsed in the frontend only: a query holding one must be requested again.
      if (!this.queryHasGambits()) {
        const usedTotal = preloadedDiscussions.payload?.meta?.page?.total;
        this.totalItems = typeof usedTotal === 'number' ? usedTotal : null;
        this.initialLoading = false;

        return Promise.resolve(preloadedDiscussions);
      }
    }

    return super.loadPage(page);
  }

  clear(): void {
    super.clear();

    this.extraDiscussions = [];
    this.pinnedIds = new Set();
  }

  protected parseResults(page: number, results: ApiResponsePlural<Discussion>): void {
    super.parseResults(page, results);

    this.recordPinned();
  }

  protected recordPinned(): void {
    this.pinnedIds = new Set(
      this.getAllItems()
        .filter((discussion) => this.isPinned(discussion))
        .map((discussion) => discussion.id()!)
    );
  }

  /**
   * Whether the API lists a discussion at the top of this list whatever its
   * latest activity. Nothing is in core: an extension that pins discussions on
   * the server overrides this to match, so that new activity goes below them.
   */
  public isPinned(discussion: Discussion): boolean {
    return false;
  }

  /**
   * Get a map of sort keys (which appear in the URL, and are used for
   * translation) to the API sort value that they represent.
   */
  sortMap(): SortMap {
    const map: any = {};

    if (this.params.q) {
      map.relevance = '';
    }
    map.latest = '-lastPostedAt';
    map.top = '-commentCount';
    map.newest = '-createdAt';
    map.oldest = 'createdAt';
    map.az = 'title';
    map.za = '-title';

    return map;
  }

  removeDiscussion(discussion: Discussion): void {
    this.eventEmitter.emit('discussion.deleted', discussion);
  }

  deleteDiscussion(discussion: Discussion): void {
    // Match by id, not by object reference: realtime hands us a discussion
    // resolved through the store, which is a fresh instance whenever the store
    // no longer holds the one already on screen. A reference check would miss
    // that copy and leave it in the list.
    const id = discussion.id();

    if (id == null) return;

    // Every page, not only the first that has it: a later one can repeat it
    // (see DiscussionList), and would bring it back.
    for (const page of this.pages) {
      const index = page.items.findIndex((d) => d.id() === id);

      if (index !== -1) page.items.splice(index, 1);
    }

    const index = this.extraDiscussions.findIndex((d) => d.id() === id);

    if (index !== -1) {
      this.extraDiscussions.splice(index, 1);
    }

    m.redraw();
  }

  /**
   * Add a discussion to the top of the list, below any pinned ones unless it is
   * pinned too. Takes it off every other list; see `moveToTop()`.
   */
  addDiscussion(discussion: Discussion): void {
    this.removeDiscussion(discussion);
    this.putOnTop(discussion);
  }

  /**
   * What `addDiscussion()` does, within this list only.
   */
  public moveToTop(discussion: Discussion): void {
    this.deleteDiscussion(discussion);
    this.putOnTop(discussion);
  }

  protected putOnTop(discussion: Discussion): void {
    this.extraDiscussions.unshift(discussion);
    this.recordPinned();

    m.redraw();
  }

  /**
   * Whether a discussion is already where `moveToTop()` would put it.
   */
  public isAtTop(discussion: Discussion): boolean {
    const id = discussion.id();
    const pinned = this.isPinned(discussion);
    let first: Discussion | undefined;

    for (const item of this.getAllItems()) {
      const itemIsPinned = this.isPinned(item);

      // Pinned since the list last moved: it would go above this one.
      if (itemIsPinned && item.id() !== id && !this.pinnedIds.has(item.id()!)) return false;

      if (pinned || !itemIsPinned) first ??= item;
    }

    return first?.id() === id;
  }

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
  public revalidate(): Promise<void> {
    return super.revalidate().then(() => {
      // `super.getPages()`, not `this.getPages()`: the override below prepends
      // `extraDiscussions`, which would match every one of them against itself.
      const listed = new Set(super.getPages().flatMap((page) => page.items.map((discussion) => discussion.id())));

      this.extraDiscussions = this.extraDiscussions.filter((discussion) => !listed.has(discussion.id()));
    });
  }

  protected getAllItems(): Discussion[] {
    // `getPages()` already prepends `extraDiscussions`, and `super` flattens
    // that — concatenating them again here would count them twice.
    return super.getAllItems();
  }

  public getPages(): Page<Discussion>[] {
    const pages = super.getPages();

    if (!this.extraDiscussions.length) return pages;

    if (!this.pinnedIds.size) return [{ number: -1, items: this.extraDiscussions }, ...pages];

    const isPinned = (discussion: Discussion) => this.pinnedIds.has(discussion.id()!);
    const isNotPinned = (discussion: Discussion) => !isPinned(discussion);

    return [
      {
        number: -1,
        items: [
          ...this.extraDiscussions.filter(isPinned),
          ...pages.flatMap((page) => page.items.filter(isPinned)),
          ...this.extraDiscussions.filter(isNotPinned),
        ],
      },
      ...pages.map((page) => (page.items.some(isPinned) ? { ...page, items: page.items.filter(isNotPinned) } : page)),
    ];
  }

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
  public activeFilters(): Record<string, any> {
    let filter = { ...((this.requestParams().filter ?? {}) as Record<string, any>) };

    // The whole filter goes through, as in `Store.find()`, not `q` alone: a
    // gambit with `predicates` (flarum/tags' `tag:`) appends to a filter key
    // already set, such as the tag of a tag page, rather than replacing it.
    if (filter.q) {
      filter = app.search.gambits.apply(this.type, filter);
    }

    // Only an empty fulltext query is ignored by the list's filters.
    return Object.fromEntries(
      Object.entries(filter)
        .filter(([key, value]) => key !== 'q' || (value != null && value !== ''))
        .map(([key, value]) => [key, value ?? ''])
    );
  }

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
  public marksEverythingAsRead(): boolean {
    const keys = Object.keys(this.activeFilters());

    return keys.length === 0 || (keys.length === 1 && keys[0] === 'unread');
  }

  /**
   * Mark the discussions in this list as read.
   *
   * The API is given the filters the list was fetched with, so a filtered list
   * only marks its own discussions read rather than the whole forum. With no
   * filters it is every discussion, which the server still records as one
   * timestamp on the user instead of a row per discussion.
   */
  public markAllAsRead(): Promise<void> {
    const filter = this.activeFilters();
    const everything = this.marksEverythingAsRead();
    const user = app.session.user;

    // Captured before the request is sent — both the discussions and the post
    // numbers to mark them read up to — not re-read from `this` once it
    // resolves. This state object is shared across navigation (switching tags,
    // say), so by the time the response comes back `getAllItems()` may already
    // belong to a different list; and reading `lastPostNumber()` only on
    // resolution would let a realtime reply arriving mid-request be shown as
    // read locally even though the server was never asked to mark it.
    const reads = this.getAllItems()
      .map((discussion) => ({ discussion, lastPostNumber: discussion.lastPostNumber() }))
      // Nothing to have read up to in a discussion whose posts are all gone.
      // Writing null would read as never having read it. The type guard also
      // narrows `lastPostNumber` to a number for the write below.
      .filter((read): read is { discussion: Discussion; lastPostNumber: number } => read.lastPostNumber != null);

    return app
      .request({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/discussions/read',
        params: { filter },
      })
      .then(() => {
        reads.forEach(({ discussion, lastPostNumber }) => {
          discussion.pushAttributes({ lastReadPostNumber: Math.max(discussion.lastReadPostNumber() ?? 0, lastPostNumber) });
        });

        // The server stamped `marked_all_as_read_at` from its own clock; the
        // old `user.save()` read that value back from the response. In the
        // "everything" case refetch the user so unread badges follow the
        // server's time rather than the browser's, which may be wrong.
        //
        // Reading discussions also reads the notifications about their posts, so
        // it carries the new counts too.
        const hasNotifications = !!user?.unreadNotificationCount();
        if (hasNotifications) app.notifications.invalidate();

        const settled = user && (everything || hasNotifications) ? app.store.find('users', user.id()!) : Promise.resolve();

        return settled.then(() => {
          m.redraw();
        });
      });
  }
}
