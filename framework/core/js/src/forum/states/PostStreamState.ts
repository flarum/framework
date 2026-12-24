import app from '../../forum/app';
import { throttle } from 'throttle-debounce';
import type Discussion from '../../common/models/Discussion';
import type Post from '../../common/models/Post';

export default class PostStreamState {
  /**
   * The number of posts to load per page.
   */
  static loadCount = 20;

  /**
   * Whether a post has everything the stream's own requests ask for (its
   * author, who liked it). Kept per post because posts outlive a stream; one
   * that isn't in here counts as complete.
   */
  protected static completeness = new WeakMap<Post, boolean>();

  /**
   * Have the stream request these posts when it reaches them, unless it already
   * has: they were only included with something else.
   */
  static markIncluded(posts: Post[]): void {
    posts.forEach((post) => {
      if (!this.completeness.has(post)) this.completeness.set(post, false);
    });
  }

  /**
   * The discussion to display the post stream for.
   */
  discussion: Discussion;

  /**
   * Whether or not the infinite-scrolling auto-load functionality is
   * disabled.
   */
  paused = false;

  loadPageTimeouts: Record<number, NodeJS.Timeout> = {};
  pagesLoading = 0;

  /**
   * How far, in total, loading pages has scrolled the page to keep the reader's
   * place, so that it isn't mistaken for the reader scrolling.
   */
  scrollAdjustment = 0;

  /**
   * Ask the next PostStream redraw to keep the post being read where it is on
   * screen. That redraw uses it up.
   */
  keepReaderInPlace = false;

  /**
   * A page of posts has arrived, or a jump has failed. PostStream ignores
   * scrolling until then, so it checks once for a reader at either end of the page.
   */
  pageArrived = false;

  /**
   * The height of each post unloaded above the window, by post ID, measured
   * while it was drawn. PostStream keeps that much empty space above the
   * posts, so unloading them moves nothing on screen, and draws them back
   * into it when the reader scrolls there. A jump drops it.
   */
  keptHeights = new Map<string, number>();

  /**
   * The sum of `keptHeights`.
   */
  keptSpace = 0;

  index = 0;
  number = 1;

  /**
   * The number of posts that are currently visible in the viewport.
   */
  visible = 1;
  visibleStart = 0;
  visibleEnd = 0;

  animateScroll = false;
  needsScroll = false;
  targetPost: { number: number } | { index: number; reply?: boolean } | null = null;

  /**
   * The description to render on the scrubber.
   */
  description = '';

  /**
   * When the page is scrolled, goToIndex is called, or the page is loaded,
   * various listeners result in the scrubber being updated with a new
   * position and values. However, if goToNumber is called, the scrubber
   * will not be updated. Accordingly, we add logic to the scrubber's
   * onupdate to update itself, but only when needed, as indicated by this
   * property.
   *
   */
  forceUpdateScrubber = false;

  loadPromise: Promise<void> | null = null;

  /**
   * Counts the jumps, so that one replaced by a later jump leaves the stream
   * alone when its posts arrive or fail to load.
   */
  protected jumps = 0;

  loadNext: () => void;
  loadPrevious: () => void;

  constructor(discussion: Discussion, includedPosts: Post[] = []) {
    this.discussion = discussion;

    // No trailing call: it would run from a timer, and during momentum iOS can drop scroll writes made outside a frame.
    // While the reader scrolls, the scroll listener calls again in its next frame.
    this.loadNext = throttle(300, true, this._loadNext);
    this.loadPrevious = throttle(300, true, this._loadPrevious);

    this.show(includedPosts);
  }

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
  update() {
    if (!this.viewingEnd()) return Promise.resolve();

    return this.syncEnd();
  }

  /**
   * Load through to the latest post in the discussion, expanding the visible
   * window to the end of the stream. Unlike update(), this places no bound on
   * how far the window has fallen behind — the caller is responsible for
   * ensuring the end was being viewed before the posts being caught up on
   * entered the store.
   */
  syncEnd(): Promise<Post[]> {
    this.visibleEnd = this.count();

    return this.loadRange(this.visibleStart, this.visibleEnd);
  }

  /**
   * Load and scroll up to the first post in the discussion.
   */
  goToFirst(): Promise<void> {
    return this.goToIndex(0);
  }

  /**
   * Load and scroll down to the last post in the discussion.
   */
  goToLast(): Promise<void> {
    return this.goToIndex(this.count() - 1, true);
  }

  /**
   * Load and scroll to a post with a certain number.
   *
   * @param number The post number to go to. If 'reply', go to the last post and scroll the reply preview into view.
   */
  goToNumber(number: number | 'reply', noAnimation = false): Promise<void> {
    // If we want to go to the reply preview, then we will go to the end of the
    // discussion and then scroll to the very bottom of the page.
    if (number === 'reply') {
      const resultPromise = this.goToLast();
      this.targetPost = { ...(this.targetPost as { index: number }), reply: true };
      return resultPromise;
    }

    this.paused = true;
    const jump = ++this.jumps;

    this.loadPromise = this.loadNearNumber(number).catch(() => this.loadFailed(jump));

    this.needsScroll = true;
    this.targetPost = { number };
    this.animateScroll = !noAnimation;
    this.number = number;

    // In this case, the redraw is only called after the response has been loaded
    // because we need to know the indices of the post range before we can
    // start scrolling to items. Calling redraw early causes issues.
    // Since this is only used for external navigation to the post stream, the delay
    // before the stream is moved is not an issue.
    return this.loadPromise.then(() => {
      if (jump === this.jumps) m.redraw();
    });
  }

  /**
   * Load and scroll to a certain index within the discussion.
   */
  goToIndex(index: number, noAnimation = false): Promise<void> {
    this.paused = true;
    const jump = ++this.jumps;

    this.loadPromise = this.loadNearIndex(index).catch(() => this.loadFailed(jump));

    this.needsScroll = true;
    this.targetPost = { index };
    this.animateScroll = !noAnimation;
    this.index = index;

    m.redraw();

    return this.loadPromise;
  }

  /**
   * A jump whose posts failed to load. The request has shown its own error;
   * the stream stops waiting for the jump, so the reader can scroll and the
   * page that asked for it (such as a discussion still loading) can carry on.
   */
  protected loadFailed(jump: number): void {
    if (jump !== this.jumps) return;

    this.paused = false;
    this.needsScroll = false;
    this.pageArrived = true;
  }

  /**
   * Load posts near a certain number and show those instead. Returns a promise.
   * If the post with the given number is already loaded, the promise will be
   * resolved immediately.
   */
  loadNearNumber(number: number): Promise<void> {
    if (this.posts().some((post) => post && Number(post.number()) === Number(number))) {
      return Promise.resolve();
    }

    // Placeholders while a stream without posts loads its first. Otherwise the reader keeps the posts they have until
    // the jump's arrive, also when the request fails.
    if (!this.visibleEnd) this.reset();

    const jump = this.jumps;

    return app.store
      .find<Post[]>('posts', {
        filter: { discussion: this.discussion.id() as string },
        page: { near: number },
      })
      .then((posts) => {
        if (jump !== this.jumps) return;

        this.reset();
        this.show(posts);
      });
  }

  /**
   * Clear the stream and load posts near a certain index. A page of posts
   * surrounding the given index will be loaded. Returns a promise. If the given
   * index is already loaded, the promise will be resolved immediately.
   */
  loadNearIndex(index: number): Promise<void> {
    if (index >= this.visibleStart && index < this.visibleEnd) {
      return Promise.resolve();
    }

    const start = this.sanitizeIndex(index - PostStreamState.loadCount / 2);
    const end = start + PostStreamState.loadCount;

    this.reset(start, end);

    const jump = this.jumps;

    return this.loadRange(start, end).then((posts) => {
      if (jump === this.jumps) this.show(posts);
    });
  }

  /**
   * The index the loaded window will start at once `_loadNext()` has unloaded
   * the page two pages back.
   */
  startAfterLoadingNext(): number {
    const twoPagesAway = this.visibleEnd - PostStreamState.loadCount * 2;
    const start = twoPagesAway > this.visibleStart && twoPagesAway >= 0 ? twoPagesAway + PostStreamState.loadCount + 1 : this.visibleStart;

    // Never unload a post still on screen, as on a viewport taller than two pages of posts. `index` is the
    // viewport's top as the scrubber last measured it, counted from 1; 0 before it has.
    return this.index ? Math.max(this.visibleStart, Math.min(start, Math.floor(this.index) - 1)) : start;
  }

  /**
   * The index the loaded window will end before (exclusive) once
   * `_loadPrevious()` has unloaded the page two pages on.
   */
  endAfterLoadingPrevious(): number {
    const twoPagesAway = this.sanitizeIndex(this.visibleStart - PostStreamState.loadCount) + PostStreamState.loadCount * 2;

    const end = twoPagesAway < this.visibleEnd && twoPagesAway <= this.count() ? twoPagesAway : this.visibleEnd;

    // Never unload a post still on screen, as in startAfterLoadingNext().
    return this.index ? Math.min(this.visibleEnd, Math.max(end, Math.ceil(this.index - 1 + this.visible))) : end;
  }

  /**
   * Load the next page of posts.
   */
  _loadNext() {
    const start = this.visibleEnd;
    const visibleStart = this.startAfterLoadingNext();
    const end = (this.visibleEnd = this.sanitizeIndex(this.visibleEnd + PostStreamState.loadCount));

    // Unload the posts which are two pages back from the page we're currently
    // loading.
    if (visibleStart !== this.visibleStart) {
      const twoPagesAway = start - PostStreamState.loadCount * 2;
      this.visibleStart = visibleStart;

      if (this.loadPageTimeouts[twoPagesAway]) {
        clearTimeout(this.loadPageTimeouts[twoPagesAway]);
        delete this.loadPageTimeouts[twoPagesAway];
        this.pagesLoading--;
      }
    }

    this.loadPage(start, end);
  }

  /**
   * Load the previous page of posts.
   */
  _loadPrevious() {
    const end = this.visibleStart;
    const visibleEnd = this.endAfterLoadingPrevious();
    const start = (this.visibleStart = this.sanitizeIndex(this.visibleStart - PostStreamState.loadCount));

    // Unload the posts which are two pages back from the page we're currently
    // loading.
    if (visibleEnd !== this.visibleEnd) {
      const twoPagesAway = visibleEnd;
      this.visibleEnd = visibleEnd;

      if (this.loadPageTimeouts[twoPagesAway]) {
        clearTimeout(this.loadPageTimeouts[twoPagesAway]);
        delete this.loadPageTimeouts[twoPagesAway];
        this.pagesLoading--;
      }
    }

    this.loadPage(start, end, true);
  }

  /**
   * Load a page of posts into the stream and redraw.
   */
  loadPage(start: number, end: number, backwards = false) {
    this.pagesLoading++;

    const inWindow = () => start >= this.visibleStart && end <= this.visibleEnd;
    const redraw = () => {
      // A jump waiting for its posts redraws itself; drawing now would scroll to a target that isn't loaded yet.
      if (this.needsScroll || !inWindow()) return;

      this.keepReaderInPlace = true;
      m.redraw.sync();
    };
    redraw();

    this.loadPageTimeouts[start] = setTimeout(
      () => {
        this.loadRange(start, end)
          .then(() => {
            this.pageArrived = true;

            // Whichever redraw draws these posts first keeps the reader in place.
            if (inWindow()) this.keepReaderInPlace = true;

            // Ours runs in a frame: during momentum scrolling iOS can drop scroll writes made from other tasks.
            return new Promise((resolve) => requestAnimationFrame(resolve));
          })
          .then(redraw)
          // The request has shown its own error. Scroll loading waits while a
          // page is loading, so the count must come down either way.
          .catch(() => {})
          .finally(() => this.pagesLoading--);
        delete this.loadPageTimeouts[start];
      },
      this.pagesLoading - 1 ? 1000 : 0
    );
  }

  /**
   * Load and inject the specified range of posts into the stream, without
   * clearing it.
   */
  loadRange(start: number, end: number): Promise<Post[]> {
    const loadIds: string[] = [];
    const loaded: Post[] = [];

    this.discussion
      .postIds()
      .slice(start, end)
      .forEach((id) => {
        const post = this.loadedPost(id);

        if (post) {
          loaded.push(post);
        } else {
          loadIds.push(id);
        }
      });

    if (loadIds.length) {
      return app.store.find<Post[]>('posts', loadIds).then((newPosts) => {
        // Also those the response left out, which would otherwise stay placeholders.
        loadIds.forEach((id) => {
          const post = app.store.getById<Post>('posts', id);
          if (post) PostStreamState.completeness.set(post, true);
        });

        const omitted = loadIds.map((id) => this.loadedPost(id)).filter((post): post is Post => !!post && !newPosts.includes(post));

        return loaded.concat(newPosts, omitted).sort((a, b) => a.number() - b.number());
      });
    }

    return Promise.resolve(loaded);
  }

  /**
   * Set up the stream with the given array of posts.
   */
  show(posts: Post[]) {
    posts.forEach((post) => PostStreamState.completeness.set(post, true));

    this.visibleStart = posts.length ? this.discussion.postIds().indexOf(posts[0].id() ?? '0') : 0;
    this.visibleEnd = this.sanitizeIndex(this.visibleStart + posts.length);
  }

  /**
   * Reset the stream so that a specific range of posts is displayed. If a range
   * is not specified, the first page of posts will be displayed.
   */
  reset(start?: number, end?: number) {
    this.visibleStart = start || 0;
    this.visibleEnd = this.sanitizeIndex(end || PostStreamState.loadCount);
    this.keptHeights = new Map();
    this.keptSpace = 0;
  }

  /**
   * Get the visible page of posts.
   */
  posts(): (Post | null)[] {
    return this.discussion
      .postIds()
      .slice(this.visibleStart, this.visibleEnd)
      .map((id) => this.loadedPost(id));
  }

  protected loadedPost(id: string): Post | null {
    const post = app.store.getById<Post>('posts', id);

    return post && post.discussion() && typeof post.canEdit() !== 'undefined' && PostStreamState.completeness.get(post) !== false ? post : null;
  }

  /**
   * Get the total number of posts in the discussion.
   */
  count(): number {
    return this.discussion.postIds().length;
  }

  /**
   * Check whether or not the scrubber should be disabled, i.e. if all of the
   * posts are visible in the viewport.
   */
  disabled(): boolean {
    return this.visible >= this.count();
  }

  /**
   * Are we currently viewing the end of the discussion?
   */
  viewingEnd(): boolean {
    // In some cases, such as if we've stickied a post, an event post
    // may have been added / removed. This means that `this.visibleEnd`
    // and`this.count()` will be out of sync by 1 post, but we are still
    // "viewing the end" of the post stream, so we should still reload
    // all posts up until the last one.
    return Math.abs(this.count() - this.visibleEnd) <= 1;
  }

  /**
   * Make sure that the given index is not outside of the possible range of
   * indexes in the discussion.
   */
  sanitizeIndex(index: number) {
    return Math.max(0, Math.min(this.count(), Math.floor(index)));
  }
}
