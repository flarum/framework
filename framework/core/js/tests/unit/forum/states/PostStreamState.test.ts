import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import PostStreamState from '../../../../src/forum/states/PostStreamState';
import DiscussionPage from '../../../../src/forum/components/DiscussionPage';
import Discussion from '../../../../src/common/models/Discussion';
import Post from '../../../../src/common/models/Post';
import m from 'mithril';
import { jest } from '@jest/globals';
import { holdRequests, settled } from '@flarum/jest-config/requests';

beforeAll(() => bootstrapForum());

let nextId = 0;

/**
 * Push a discussion whose `posts` relationship lists `postCount` posts, and
 * load the posts at `loadedOffsets` (0-based positions in that list) into the
 * store as real posts. Mirrors the shape the server embeds in the preloaded
 * discussion document on a cold page load.
 *
 * Every call uses a fresh, globally-unique id range so that posts left in the
 * shared `app.store` by earlier tests can never leak into a later one — the
 * store accumulates across tests in a file and there is no reset helper.
 *
 * Returns the discussion plus the list of all post ids (in stream order).
 */
function seedStore(postCount: number, loadedOffsets: number[]): { discussion: Discussion; postIds: string[] } {
  const base = nextId;
  nextId += postCount + 1;

  const discussionId = String(base);
  const postIds = Array.from({ length: postCount }, (_, i) => String(base + 1 + i));

  app.store.pushPayload({
    data: {
      id: discussionId,
      type: 'discussions',
      attributes: { title: 'Discussion title' },
      relationships: {
        posts: { data: postIds.map((id) => ({ id, type: 'posts' })) },
      },
    },
  });

  pushPosts(discussionId, postIds, loadedOffsets);

  return { discussion: app.store.getById<Discussion>('discussions', discussionId)!, postIds };
}

function pushPosts(discussionId: string, postIds: string[], offsets: number[]) {
  app.store.pushPayload({
    data: offsets.map((offset) => ({
      id: postIds[offset],
      type: 'posts',
      attributes: {
        number: offset + 1,
        contentType: 'comment',
        canEdit: false,
        createdAt: new Date(),
        contentHtml: `<p>Post ${postIds[offset]}</p>`,
      },
      relationships: { discussion: { data: { id: discussionId, type: 'discussions' } } },
    })),
  });
}

function offsets(from: number, to: number): number[] {
  return Array.from({ length: to - from }, (_, i) => from + i);
}

function postsFor(ids: string[]): Post[] {
  return ids.map((id) => app.store.getById<Post>('posts', id)!);
}

// preloadedNearPage needs no component state, so we can call it off a bare
// prototype instance.
function nearPage(discussion: Discussion, pagePostIds?: string[]): Post[] {
  const page = Object.create(DiscussionPage.prototype) as DiscussionPage;
  return page.preloadedNearPage(discussion as any, pagePostIds);
}

describe('PostStreamState', () => {
  // Regression tests for #4703 / #4702 (and the #4137 it must not reintroduce).
  //
  // On a cold discussion-page load the server embeds the page of posts in the
  // preloaded document. Seeding the stream with them avoids a redundant
  // GET /api/posts round-trip (the #4703 LCP fix). But the visible-window math
  // in show() assumes the seed is contiguous in postIds() order; a
  // non-contiguous seed leaves an unloaded id inside the window that renders
  // as a perpetually-loading post — the #4137 failure mode. These lock both
  // behaviours in.
  describe('window seeding', () => {
    test('a contiguous seed produces a window covering exactly those posts, with no gaps', () => {
      const { discussion, postIds } = seedStore(8, [0, 1, 2, 3]);

      const state = new PostStreamState(discussion, postsFor(postIds.slice(0, 4)));

      expect((state as any).visibleStart).toBe(0);
      expect((state as any).visibleEnd).toBe(4);
      expect(state.posts().every((p) => p !== null)).toBe(true);
      expect(state.posts()).toHaveLength(4);
    });

    test('a mid-stream contiguous seed windows around the right offset', () => {
      const { discussion, postIds } = seedStore(20, [9, 10, 11, 12]);

      const state = new PostStreamState(discussion, postsFor(postIds.slice(9, 13)));

      expect((state as any).visibleStart).toBe(9);
      expect((state as any).visibleEnd).toBe(13);
      expect(state.posts().every((p) => p !== null)).toBe(true);
    });

    test('an empty seed leaves the window at the baseline (in-app navigation path is unchanged)', () => {
      const { discussion } = seedStore(4, []);

      const seeded = new PostStreamState(discussion, []);
      const baseline = new PostStreamState(discussion);

      expect((seeded as any).visibleStart).toBe((baseline as any).visibleStart);
      expect((seeded as any).visibleEnd).toBe((baseline as any).visibleEnd);
      expect((seeded as any).visibleStart).toBe(0);
      expect((seeded as any).visibleEnd).toBe(0);
    });
  });

  describe('DiscussionPage.preloadedNearPage (contiguity guard for #4137)', () => {
    test('returns the full run when every post is loaded and contiguous', () => {
      const { discussion, postIds } = seedStore(4, [0, 1, 2, 3]);

      expect(nearPage(discussion).map((p) => p.id())).toEqual(postIds);
    });

    test('drops a non-contiguous stray post so the seed cannot corrupt the window (#4137)', () => {
      // Posts at offsets 0,1 are loaded and contiguous; offset 4 is also loaded
      // (e.g. pulled in by an extension relationship) but 2,3 between them are
      // not. The longest contiguous run is the first two — the stray must be excluded.
      const { discussion, postIds } = seedStore(6, [0, 1, 4]);

      const page = nearPage(discussion);
      expect(page.map((p) => p.id())).toEqual(postIds.slice(0, 2));

      // Feeding that seed into the stream yields a clean, gap-free window.
      const state = new PostStreamState(discussion, page);
      expect(state.posts().every((p) => p !== null)).toBe(true);
    });

    test('picks the longest contiguous run when there are several', () => {
      // Runs: offsets [0,1] and [4,5,6]; the longer (latter) should win.
      const { discussion, postIds } = seedStore(8, [0, 1, 4, 5, 6]);

      expect(nearPage(discussion).map((p) => p.id())).toEqual(postIds.slice(4, 7));
    });

    test('returns the page the document names, not a longer run of other included posts', () => {
      const { discussion, postIds } = seedStore(21, [0, 1, 2, 20]);

      expect(nearPage(discussion, [postIds[20]]).map((p) => p.id())).toEqual([postIds[20]]);
    });

    test('does not extend the page with an included post right next to it', () => {
      const { discussion, postIds } = seedStore(6, [0, 1, 2, 3]);

      expect(nearPage(discussion, postIds.slice(0, 3)).map((p) => p.id())).toEqual(postIds.slice(0, 3));
    });

    test('returns an empty array when no posts are loaded (in-app navigation)', () => {
      const { discussion } = seedStore(3, []);

      expect(nearPage(discussion)).toEqual([]);
    });
  });

  describe('posts that were only included by the discussion', () => {
    let find: ReturnType<typeof jest.spyOn>;

    afterEach(() => find.mockRestore());

    function stream(respond: (ids: string[]) => Promise<Post[]>) {
      const { discussion, postIds } = seedStore(6, [0, 1, 2, 4, 5]);
      find = jest.spyOn(app.store, 'find').mockImplementation(((_type: string, ids: string[]) => respond(ids)) as any);

      PostStreamState.markIncluded(postsFor([postIds[4]]));

      return { discussion, postIds, state: new PostStreamState(discussion, postsFor(postIds.slice(0, 3))) };
    }

    test('are requested when the stream reaches them, then count as loaded', async () => {
      const { postIds, state } = stream((ids) => Promise.resolve(postsFor(ids).filter(Boolean)));

      state.visibleEnd = 6;
      expect(state.posts()[4]).toBeNull();

      await state.loadRange(3, 6);

      expect(find).toHaveBeenCalledWith('posts', [postIds[3], postIds[4]]);
      expect(state.posts()[4]?.id()).toBe(postIds[4]);

      find.mockClear();
      await state.loadRange(4, 6);
      expect(find).not.toHaveBeenCalled();
    });

    test('are requested again after a request for them failed', async () => {
      const { postIds, state } = stream(() => Promise.reject(new Error('offline')));

      await expect(state.loadRange(4, 6)).rejects.toThrow('offline');
      await expect(state.loadRange(4, 6)).rejects.toThrow('offline');

      expect(find).toHaveBeenLastCalledWith('posts', [postIds[4]]);
    });

    test('are still requested by a later stream, until one has loaded them', async () => {
      const { discussion, postIds } = stream((ids) => Promise.resolve(postsFor(ids)));

      await new PostStreamState(discussion).loadRange(4, 6);
      expect(find).toHaveBeenCalledWith('posts', [postIds[4]]);

      find.mockClear();
      PostStreamState.markIncluded(postsFor([postIds[4]]));
      await new PostStreamState(discussion).loadRange(4, 6);
      expect(find).not.toHaveBeenCalled();
    });

    test('stay visible when the response leaves them out', async () => {
      const { postIds, state } = stream(() => Promise.resolve([]));

      state.visibleEnd = 6;
      await state.loadRange(4, 6);

      expect(state.posts()[4]?.id()).toBe(postIds[4]);
    });

    test('can be jumped to when the response leaves them out', async () => {
      const { postIds, state } = stream((ids) => Promise.resolve(postsFor(ids.filter((id) => id !== postIds[4])).filter(Boolean)));

      await state.goToIndex(4);

      expect(state.posts().map((p) => p?.id())).toContain(postIds[4]);
    });

    test('count as loaded once they are part of a page that is shown', () => {
      const { postIds, state } = stream(() => Promise.resolve([]));

      state.show(postsFor(postIds.slice(4, 6)));

      expect(state.posts().map((p) => p?.id())).toEqual(postIds.slice(4, 6));
    });
  });

  // Regression tests for #4717 — catching up after a missed-event gap.
  //
  // update() guards on viewingEnd(), which tolerates a drift of at most one
  // post. That covers the live-event case (exactly one new post since the
  // last sync), but once ≥2 posts have entered the store — e.g. one was
  // missed while a realtime connection was down and the next live event
  // refetched the discussion — every update() call returns early and
  // live-append is permanently dead. syncEnd() is the unbounded variant that
  // realtime catch-up paths call after capturing end-ness up front.
  describe('update() / syncEnd() after a missed-event gap (#4717)', () => {
    test('update() appends a single new post when viewing the end (live-event path)', async () => {
      const { discussion, postIds } = seedStore(5, [0, 1, 2, 3, 4]);
      // Window synced through post 4 of 5: one post arrived since.
      const state = new PostStreamState(discussion, postsFor(postIds.slice(0, 4)));

      await state.update();

      expect((state as any).visibleEnd).toBe(5);
      expect(state.posts()).toHaveLength(5);
      expect(state.posts().every((p) => p !== null)).toBe(true);
    });

    test('update() refuses once the window is two or more posts behind (locks the guard semantics)', async () => {
      const { discussion, postIds } = seedStore(6, [0, 1, 2, 3, 4, 5]);
      // Window synced through post 4, but TWO posts entered the store since
      // (one missed while disconnected + one live): bookkeeping alone cannot
      // tell this apart from viewing an interior window, so update() must
      // not append — callers with better knowledge use syncEnd().
      const state = new PostStreamState(discussion, postsFor(postIds.slice(0, 4)));

      await state.update();

      expect((state as any).visibleEnd).toBe(4);
    });

    test('syncEnd() loads through to the latest post no matter how far behind the window is', async () => {
      const { discussion, postIds } = seedStore(8, [0, 1, 2, 3, 4, 5, 6, 7]);
      const state = new PostStreamState(discussion, postsFor(postIds.slice(0, 4)));

      await state.syncEnd();

      expect((state as any).visibleEnd).toBe(8);
      expect(state.posts()).toHaveLength(8);
      expect(state.posts().every((p) => p !== null)).toBe(true);
    });
  });
});

describe('PostStreamState page unloading', () => {
  afterEach(() => jest.restoreAllMocks());

  function streamOver(start: number, end: number) {
    const { discussion } = seedStore(120, []);
    const stream = new PostStreamState(discussion, []);
    stream.reset(start, end);
    stream.loadPage = () => {};

    return stream;
  }

  it('says where the stream will start after loading the next page', () => {
    const stream = streamOver(0, 60);
    const expected = stream.startAfterLoadingNext();

    stream._loadNext();

    expect(expected).toBe(41);
    expect(stream.visibleStart).toBe(expected);
  });

  it('says the start stays put when loading the next page unloads nothing', () => {
    const stream = streamOver(0, 20);

    expect(stream.startAfterLoadingNext()).toBe(0);
  });

  it('says where the stream will end after loading the previous page', () => {
    const stream = streamOver(40, 100);
    const expected = stream.endAfterLoadingPrevious();

    stream._loadPrevious();

    expect(expected).toBe(60);
    expect(stream.visibleEnd).toBe(expected);
  });

  it('says the end stays put when loading the previous page unloads nothing', () => {
    const stream = streamOver(20, 40);

    expect(stream.endAfterLoadingPrevious()).toBe(40);
  });

  it('adds up how far it scrolls the page to keep the reader in place', () => {
    jest.useFakeTimers();
    const stream = streamOver(0, 60);
    delete (stream as any).loadPage;

    const item = document.createElement('div');
    item.className = 'PostStream-item';
    item.dataset.index = '59';
    document.body.appendChild(item);

    let scrollY = 1000;
    let grown = false;
    const scrollYDescriptor = Object.getOwnPropertyDescriptor(window, 'scrollY');
    Object.defineProperty(window, 'scrollY', { configurable: true, get: () => scrollY });
    jest.spyOn($.fn, 'scrollTop').mockImplementation(function (this: JQuery, value?: number) {
      if (value === undefined) return scrollY;
      scrollY = value;
      return this;
    } as any);
    jest.spyOn($.fn, 'offset').mockImplementation(() => ({ top: grown ? 5000 : 2000, left: 0 }));
    jest.spyOn(m.redraw, 'sync').mockImplementation(() => {
      grown = true;
    });

    stream.loadPage(0, 20, true);

    expect(stream.scrollAdjustment).toBe(3000);

    jest.clearAllTimers();
    jest.useRealTimers();
    jest.restoreAllMocks();
    if (scrollYDescriptor) Object.defineProperty(window, 'scrollY', scrollYDescriptor);
    item.remove();
  });

  // During momentum scrolling iOS Safari drops a scroll write made from a network callback, and the page jumps.
  it('draws the posts that arrive in an animation frame', async () => {
    const stream = streamOver(0, 40);
    delete (stream as any).loadPage;
    jest.spyOn(stream, 'loadRange').mockResolvedValue([]);
    const frames: FrameRequestCallback[] = [];
    jest.spyOn(window, 'requestAnimationFrame').mockImplementation((callback) => frames.push(callback));
    const sync = jest.spyOn(m.redraw, 'sync').mockImplementation(() => {});

    stream.loadPage(20, 40);
    await new Promise((resolve) => setTimeout(resolve, 10));

    expect(sync).toHaveBeenCalledTimes(1);
    expect(stream.pagesLoading).toBe(1);

    frames.forEach((callback) => callback(0));
    await new Promise((resolve) => setTimeout(resolve, 10));

    expect(sync).toHaveBeenCalledTimes(2);
    expect(stream.pagesLoading).toBe(0);

    jest.restoreAllMocks();
  });

  // Another redraw before that frame would draw the posts without keeping the reader in place.
  it('keeps the placeholders of arriving posts until their frame', async () => {
    const { discussion, postIds } = seedStore(120, []);
    const stream = new PostStreamState(discussion, []);
    stream.reset(0, 40);
    const arrived = Array.from({ length: 20 }, (_, i) => 20 + i);
    jest.spyOn(stream, 'loadRange').mockImplementation(async () => {
      pushPosts(discussion.id()!, postIds, arrived);
      return [];
    });
    const frames: FrameRequestCallback[] = [];
    jest.spyOn(window, 'requestAnimationFrame').mockImplementation((callback) => frames.push(callback));
    jest.spyOn(m.redraw, 'sync').mockImplementation(() => {});

    stream.loadPage(20, 40);
    await new Promise((resolve) => setTimeout(resolve, 10));

    expect(stream.posts()[20]).toBeNull();

    frames.forEach((callback) => callback(0));
    await new Promise((resolve) => setTimeout(resolve, 10));

    expect(stream.posts()[20]).not.toBeNull();

    jest.restoreAllMocks();
  });

  it('draws the arrived posts that scrolling left partly in the window', async () => {
    const { discussion, postIds } = seedStore(120, []);
    const stream = new PostStreamState(discussion, []);
    stream.reset(0, 40);
    const requests = holdRequests(app.store, 'find');
    const redraw = jest.spyOn(m, 'redraw').mockImplementation(() => {});
    Object.assign(m.redraw, { sync: jest.fn() });

    stream.loadPage(20, 40);
    await settled();
    stream.visibleStart = 30;
    stream.visibleEnd = 60;
    pushPosts(discussion.id()!, postIds, offsets(20, 40));
    await requests[0].resolve(postsFor(postIds.slice(20, 40)));

    expect(redraw).toHaveBeenCalled();
    expect(stream.posts()[0]).not.toBeNull();

    jest.restoreAllMocks();
  });

  // A jump while a page is loading: the jump's posts show at once, and the older page leaves the new window alone.
  describe('a jump while a page is loading', () => {
    let stream: PostStreamState;
    let postIds: string[];
    let discussionId: string;
    let requests: ReturnType<typeof holdRequests>;
    let redraw: ReturnType<typeof jest.spyOn>;
    let sync: jest.Mock;

    beforeEach(async () => {
      const seeded = seedStore(120, offsets(0, 20));
      postIds = seeded.postIds;
      discussionId = seeded.discussion.id()!;
      stream = new PostStreamState(seeded.discussion, postsFor(postIds.slice(0, 20)));
      stream.visibleEnd = 40;

      requests = holdRequests(app.store, 'find');
      redraw = jest.spyOn(m, 'redraw').mockImplementation(() => {});
      sync = jest.fn();
      Object.assign(m.redraw, { sync });

      stream.loadPage(20, 40);
      await settled();
      sync.mockClear();
    });

    afterEach(() => jest.restoreAllMocks());

    // Answers a request with the posts at these offsets, as the API would.
    const answer = (request: number, from: number, to: number) => {
      pushPosts(discussionId, postIds, offsets(from, to));
      return requests[request].resolve(postsFor(postIds.slice(from, to)));
    };
    const shown = (number: number) => stream.posts().some((post) => post?.number() === number);

    it('shows a target inside that page as soon as the jump has loaded it', async () => {
      const jump = stream.goToNumber(30);
      await answer(1, 19, 39);
      await jump;

      expect(shown(30)).toBe(true);

      await answer(0, 20, 40);

      expect(sync).not.toHaveBeenCalled();
      expect(redraw).toHaveBeenCalledTimes(1);
      expect(shown(30)).toBe(true);
    });

    it('does not redraw for the old page while the jump still waits for its posts', async () => {
      const jump = stream.goToNumber(100);
      await answer(0, 20, 40);

      expect(redraw).not.toHaveBeenCalled();
      expect(stream.needsScroll).toBe(true);

      await answer(1, 89, 109);
      await jump;

      expect(redraw).toHaveBeenCalledTimes(1);
      expect(shown(100)).toBe(true);
    });

    it('draws the posts above a target that overlaps that page in the same redraw as the target', async () => {
      const jump = stream.goToNumber(45);
      await answer(1, 34, 54);
      await jump;

      expect(stream.posts().every((post) => post !== null)).toBe(true);

      await answer(0, 20, 40);

      expect(sync).not.toHaveBeenCalled();
      expect(redraw).toHaveBeenCalledTimes(1);
      expect(stream.posts().every((post) => post !== null)).toBe(true);
    });

    it.each([30, 45])('shows target %i when the old page arrives before the jump', async (number) => {
      const jump = stream.goToNumber(number);
      await answer(0, 20, 40);

      expect(redraw).not.toHaveBeenCalled();

      await answer(1, number - 11, number + 9);
      await jump;

      expect(shown(number)).toBe(true);
      expect(stream.posts().every((post) => post !== null)).toBe(true);
    });

    // A second page waits a second before its request; a jump in that second no longer needs it.
    it('drops a page of the old window that was not requested yet', async () => {
      stream.loadPage(40, 60);
      const jump = stream.goToNumber(50);
      await new Promise((resolve) => setTimeout(resolve, 1100));

      expect(requests).toHaveLength(2);

      await answer(1, 39, 59);
      await jump;
      await answer(0, 20, 40);

      expect(shown(50)).toBe(true);
      expect(stream.arrivingPostIds.size).toBe(0);
      expect(stream.pagesLoading).toBe(0);
    });

    it('keeps holding posts that a page of the new window waits for when the old page arrives', async () => {
      stream.goToNumber(30);
      stream.loadPage(20, 40);
      await new Promise((resolve) => setTimeout(resolve, 1100));
      stream.visibleEnd = 40;
      await answer(0, 20, 40);

      expect(stream.posts()[20]).toBeNull();
    });
  });

  // reset() puts the window at the start, so an old page there lies inside it.
  it('does not redraw for an old page that lies inside the window a jump set up', async () => {
    const { discussion, postIds } = seedStore(120, offsets(20, 60));
    const stream = new PostStreamState(discussion, postsFor(postIds.slice(20, 60)));
    const requests = holdRequests(app.store, 'find');
    const redraw = jest.spyOn(m, 'redraw').mockImplementation(() => {});
    const sync = jest.fn();
    Object.assign(m.redraw, { sync });

    stream.visibleStart = 0;
    stream.loadPage(0, 20, true);
    await settled();
    sync.mockClear();
    const jump = stream.goToNumber(100);
    pushPosts(discussion.id()!, postIds, offsets(0, 20));
    await requests[0].resolve(postsFor(postIds.slice(0, 20)));

    expect(sync).not.toHaveBeenCalled();
    expect(redraw).not.toHaveBeenCalled();

    pushPosts(discussion.id()!, postIds, offsets(89, 109));
    await requests[1].resolve(postsFor(postIds.slice(89, 109)));
    await jump;

    expect(stream.posts().some((post) => post?.number() === 100)).toBe(true);
  });

  it('stops holding back the posts of a page that failed to load', async () => {
    const { discussion, postIds } = seedStore(120, []);
    const stream = new PostStreamState(discussion, []);
    stream.reset(0, 40);
    jest.spyOn(stream, 'loadRange').mockImplementation(async () => {
      pushPosts(discussion.id()!, postIds, [20]);
      throw new Error('request failed');
    });
    jest.spyOn(m.redraw, 'sync').mockImplementation(() => {});

    stream.loadPage(20, 40);
    await new Promise((resolve) => setTimeout(resolve, 10));

    expect(stream.posts()[20]).not.toBeNull();
    expect(stream.pagesLoading).toBe(0);

    jest.restoreAllMocks();
  });
});
