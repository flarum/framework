import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import PostStream from '../../../../src/forum/components/PostStream';
import PostStreamState from '../../../../src/forum/states/PostStreamState';
import CommentPost from '../../../../src/forum/components/CommentPost';
import m from 'mithril';
import { jest } from '@jest/globals';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => jest.restoreAllMocks());

const settled = () => new Promise((resolve) => setTimeout(resolve, 0));
// PostStream corrects the scroll position in a microtask once a redraw is done.
const flush = () => Promise.resolve();

// The store outlives each test, so every discussion gets ids of its own.
let nextId = 9000;

// A discussion of 120 posts, with posts at the given offsets in the store.
function discussionWith(loaded) {
  const discussionId = String(nextId);
  const ids = Array.from({ length: 120 }, (_, i) => String(nextId + 1 + i));
  nextId += 121;
  app.store.pushPayload({
    data: {
      id: discussionId,
      type: 'discussions',
      attributes: { title: 'Discussion title' },
      relationships: { posts: { data: ids.map((id) => ({ id, type: 'posts' })) } },
    },
  });
  const push = (from, to, createdAt = () => new Date()) => {
    app.store.pushPayload({
      data: ids.slice(from, to).map((id, i) => ({
        id,
        type: 'posts',
        attributes: { number: from + i + 1, contentType: 'comment', canEdit: false, createdAt: createdAt(from + i), contentHtml: '<p></p>' },
        relationships: { discussion: { data: { id: discussionId, type: 'discussions' } } },
      })),
    });
    return ids.slice(from, to).map((id) => app.store.getById('posts', id));
  };
  push(...loaded);

  return { discussion: app.store.getById('discussions', discussionId), push };
}

// A stream with the first 20 posts loaded, a page of posts 21-40 requested, and requests that wait for the test.
async function streamLoadingAPage() {
  const { discussion, push } = discussionWith([0, 0]);
  const stream = new PostStreamState(discussion, push(0, 20));
  stream.visibleEnd = 40;

  const requests = [];
  jest.spyOn(app.store, 'find').mockImplementation(() => new Promise((resolve, reject) => requests.push({ resolve, reject })));
  jest.spyOn(m, 'redraw').mockImplementation(() => {});
  Object.assign(m.redraw, { sync: jest.fn() });

  stream.loadPage(20, 40);
  await settled();
  m.redraw.sync.mockClear();

  const answer = async (request, from, to) => {
    requests[request].resolve(push(from, to));
    await settled();
  };
  const shown = (number) => stream.posts().some((post) => post?.number() === number);

  return { stream, requests, answer, shown };
}

test('a jump while a page is loading shows its own posts at once', async () => {
  const { stream, answer, shown } = await streamLoadingAPage();

  const jump = stream.goToNumber(30);
  await answer(1, 19, 39);
  await jump;

  expect(shown(30)).toBe(true);

  await answer(0, 20, 40);

  expect(m.redraw.sync).not.toHaveBeenCalled();
});

// During momentum scrolling iOS can drop a scroll write made from a network callback.
test('draws arrived posts in a frame, asking PostStream to keep the reader in place', async () => {
  const { stream, requests, answer } = await streamLoadingAPage();
  const frames = [];
  jest.spyOn(window, 'requestAnimationFrame').mockImplementation((callback) => frames.push(callback));
  const anchored = [];
  // As PostStream does: each redraw uses the request up.
  m.redraw.sync.mockImplementation(() => {
    anchored.push(stream.keepReaderInPlace);
    stream.keepReaderInPlace = false;
  });

  await answer(0, 20, 40);

  expect(anchored).toEqual([]);
  // Another redraw before that frame draws the posts too, so it must keep the reader in place as well.
  expect(stream.keepReaderInPlace).toBe(true);
  expect(stream.pagesLoading).toBe(1);

  frames.forEach((callback) => callback(0));
  await settled();

  expect(anchored).toEqual([true]);
  expect(stream.pagesLoading).toBe(0);
  expect(requests).toHaveLength(1);
});

test('draws nothing for a page that arrives after it has left the window', async () => {
  const { stream, answer } = await streamLoadingAPage();
  jest.spyOn(window, 'requestAnimationFrame').mockImplementation((callback) => callback(0));
  stream.visibleStart = 41;
  stream.visibleEnd = 80;
  stream.keepReaderInPlace = false;

  await answer(0, 20, 40);

  expect(m.redraw.sync).not.toHaveBeenCalled();
  expect(stream.keepReaderInPlace).toBe(false);
});

test('Load more during a jump leaves the jump its own posts', async () => {
  const { stream, answer, shown } = await streamLoadingAPage();

  const jump = stream.goToNumber(60);
  stream._loadNext();
  await answer(1, 49, 69);
  await jump;

  expect(shown(60)).toBe(true);
  expect(stream.posts()).not.toContain(null);
});

test('a jump that fails leaves the reader the posts they had, and the page still loading for them', async () => {
  const { stream, requests, answer, shown } = await streamLoadingAPage();

  const jump = stream.goToNumber(100);
  requests[1].reject(new Error('offline'));
  await jump;

  expect(shown(1)).toBe(true);

  await answer(0, 20, 40);

  expect(m.redraw.sync).toHaveBeenCalled();
  expect(shown(40)).toBe(true);
  expect(stream.posts()).not.toContain(null);
});

test('a failed jump deep in the discussion leaves no placeholders behind', async () => {
  const { discussion, push } = discussionWith([0, 0]);
  const stream = new PostStreamState(discussion, push(50, 70));
  jest.spyOn(app.store, 'find').mockRejectedValue(new Error('offline'));

  await stream.goToNumber(100);

  expect([stream.visibleStart, stream.visibleEnd]).toEqual([50, 70]);
  expect(stream.posts()).not.toContain(null);
});

describe('a jump replaced by a later one', () => {
  // Posts 61-80 loaded, and jumps whose requests wait for the test.
  function jumping() {
    const { discussion, push } = discussionWith([0, 0]);
    const stream = new PostStreamState(discussion, push(60, 80));
    const requests = [];
    jest.spyOn(app.store, 'find').mockImplementation(() => new Promise((resolve, reject) => requests.push({ resolve, reject })));
    jest.spyOn(m, 'redraw').mockImplementation(() => {});

    return { stream, push, requests };
  }

  test('to a number leaves the window alone when its posts arrive', async () => {
    const { stream, push, requests } = jumping();

    const replaced = stream.goToNumber(110);
    await stream.goToNumber(72);
    m.redraw.mockClear();
    requests[0].resolve(push(100, 120));
    await replaced;

    expect([stream.visibleStart, stream.visibleEnd]).toEqual([60, 80]);
    // A redraw would use up the scroll of a later jump still waiting for its posts.
    expect(m.redraw).not.toHaveBeenCalled();
  });

  test('to an index leaves the window alone when its posts arrive', async () => {
    const { stream, push, requests } = jumping();

    const replaced = stream.goToIndex(110);
    const latest = stream.goToNumber(30);
    requests[1].resolve(push(20, 40));
    await latest;
    requests[0].resolve(push(100, 120));
    await replaced;

    expect([stream.visibleStart, stream.visibleEnd]).toEqual([20, 40]);
  });

  test('leaves the later jump waiting when it fails', async () => {
    const { stream, requests } = jumping();

    const replaced = stream.goToNumber(110);
    stream.goToNumber(30);
    requests[0].reject(new Error('offline'));
    await replaced;

    expect(stream.needsScroll).toBe(true);
    expect(stream.paused).toBe(true);
  });
});

test('keeps loading pages after a request fails', async () => {
  const { stream, requests } = await streamLoadingAPage();

  requests[0].reject(new Error('offline'));
  await settled();

  expect(stream.pagesLoading).toBe(0);
});

describe('PostStream keeps the reader in place', () => {
  const placeholderHeight = 100;
  const postHeight = 300;
  const timeGapHeight = 50;
  let container;
  let writes;
  // How far the browser has scrolled past the page's scrollY: on iOS it keeps flinging while a redraw runs.
  let lead;
  // When set, the browser cuts scrollY off at the page end during a redraw that makes the page shorter.
  let viewport;
  // Height added to an item by index, as a post's own hooks or an extension can.
  let grown;

  function mount(loaded, windowEnd = 60) {
    const { discussion, push } = discussionWith(loaded);
    const stream = new PostStreamState(discussion, []);
    stream.reset(0, windowEnd);
    stream.loadNext = jest.fn();
    stream.loadPrevious = jest.fn();

    let vnode;
    container = document.createElement('div');
    document.body.appendChild(container);
    m.mount(container, { view: () => (vnode = m(PostStream, { discussion, stream, onPositionChange: jest.fn() })) });
    vnode.state.getMarginTop = () => 0;
    layOut();

    return { stream, push, component: vnode.state };
  }

  // Stacks the kept space and the items: a loaded post is taller than a placeholder.
  function layOut() {
    const items = () => Array.from(container.querySelectorAll('.PostStream-space, .PostStream-item[data-index]'));
    const gap = (item) => (item.querySelector(':scope > .PostStream-timeGap') ? timeGapHeight : 0);
    const height = (item) =>
      item.classList.contains('PostStream-space')
        ? parseFloat(item.style.height)
        : (item.dataset.number ? postHeight : placeholderHeight) + gap(item) + (grown[item.dataset.index] || 0);
    const top = (item) => {
      let y = 0;
      for (const other of items()) {
        if (other === item) return y;
        y += height(other);
      }
      return 0;
    };

    const clampToPageEnd = () => {
      const end = items().reduce((sum, item) => sum + height(item), 0) - viewport;
      if (window.scrollY > end) window.scrollY = end;
    };

    jest.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function () {
      if (viewport) clampToPageEnd();
      const y = top(this) - window.scrollY;
      const h = height(this);
      return { top: y, bottom: y + h, left: 0, right: 0, width: 0, height: h, x: 0, y };
    });
    jest.spyOn($.fn, 'scrollTop').mockImplementation(function (value) {
      if (value === undefined) return window.scrollY;
      writes++;
      window.scrollY = value;
      lead = 0;
      return this;
    });
    const outerHeight = $.fn.outerHeight;
    jest.spyOn($.fn, 'outerHeight').mockImplementation(function (...args) {
      return this.hasClass('PostStream-timeGap') ? timeGapHeight : outerHeight.apply(this, args);
    });
    jest.spyOn(window, 'scrollBy').mockImplementation((x, y) => {
      writes++;
      window.scrollY += y;
    });
  }

  const onScreen = () =>
    Array.from(container.querySelectorAll('.PostStream-item[data-index]')).find((item) => item.getBoundingClientRect().bottom > 0)?.dataset.index;

  beforeAll(() => {
    // jsdom has none; PostStream observes its items with one.
    globalThis.ResizeObserver ??= class {
      observe() {}
      unobserve() {}
      disconnect() {}
    };
  });

  beforeEach(() => {
    writes = 0;
    lead = 0;
    viewport = undefined;
    grown = {};
    // jsdom has no CSS.supports; by default the browser anchors scrolling, as Safari does from iOS 27.
    globalThis.CSS = { supports: (property) => property === 'overflow-anchor' };
  });

  afterEach(() => {
    jest.useRealTimers();
    m.mount(container, null);
    container.remove();
    window.scrollY = 0;
  });

  test('keeps the post on screen in place when posts above it arrive', async () => {
    const { stream, push } = mount([20, 60]);
    window.scrollY = 20 * placeholderHeight + 10 * postHeight;
    expect(onScreen()).toBe('30');

    push(0, 20);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(onScreen()).toBe('30');
    expect(window.scrollY).toBe(30 * postHeight);
    expect(stream.scrollAdjustment).toBe(20 * (postHeight - placeholderHeight));
  });

  // A link to a deleted post.
  test('keeps the post on screen in place while a jump whose post does not exist settles', async () => {
    const { stream, push, component } = mount([20, 60]);
    window.scrollY = 20 * placeholderHeight + 10 * postHeight;
    component.settling = true;
    component.settlingTarget = { number: 999 };

    push(0, 20);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(onScreen()).toBe('30');
  });

  test('keeps what the browser scrolled during the redraw', async () => {
    const { stream, push } = mount([20, 60]);
    window.scrollY = 20 * placeholderHeight + 10 * postHeight;
    lead = 500;

    push(0, 20);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(window.scrollY + lead).toBe(30 * postHeight + 500);
    expect(stream.scrollAdjustment).toBe(20 * (postHeight - placeholderHeight));
  });

  test('writes the absolute position in a browser without scroll anchoring', async () => {
    const { stream, push } = mount([20, 60]);
    window.scrollY = 20 * placeholderHeight + 10 * postHeight;
    lead = 500;
    globalThis.CSS.supports = () => false;

    push(0, 20);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(window.scrollBy).not.toHaveBeenCalled();
    expect(window.scrollY + lead).toBe(30 * postHeight);
  });

  test('writes the absolute position when the browser moved the page itself during the redraw', async () => {
    const { stream, push, component } = mount([20, 60]);
    window.scrollY = 20 * placeholderHeight + 10 * postHeight;
    // As native scroll anchoring or a clamp to a shorter page does.
    const view = component.view.bind(component);
    component.view = () => {
      window.scrollY += 50;
      return view();
    };

    push(0, 20);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(window.scrollBy).not.toHaveBeenCalled();
    expect(window.scrollY).toBe(30 * postHeight);
  });

  const space = () => container.querySelector('.PostStream-space');

  // Posts 0-60 loaded, the reader at post 45 when the next page loads and core unloads the first 41.
  async function readingOnPastUnloadedPosts() {
    const mounted = mount([0, 120], 60);
    jest.spyOn(app.store, 'find').mockImplementation(() => new Promise(() => {}));
    window.scrollY = 45 * postHeight;

    mounted.stream._loadNext();
    // As if the page had arrived: these tests are about the posts already loaded.
    Object.values(mounted.stream.loadPageTimeouts).forEach(clearTimeout);
    mounted.stream.pagesLoading = 0;
    await flush();

    return mounted;
  }

  test('keeps the space of posts unloaded above the reader, so it needs no scroll write', async () => {
    const { stream } = await readingOnPastUnloadedPosts();

    expect(stream.visibleStart).toBe(41);
    expect(space().style.height).toBe(41 * postHeight + 'px');
    expect(onScreen()).toBe('45');
    expect(window.scrollY).toBe(45 * postHeight);
    expect(writes).toBe(0);
  });

  test('posts loaded back above the reader take their kept space', async () => {
    const { stream } = await readingOnPastUnloadedPosts();
    window.scrollY = 42 * postHeight;

    stream._loadPrevious();
    Object.values(stream.loadPageTimeouts).forEach(clearTimeout);
    stream.pagesLoading = 0;
    await flush();

    expect(stream.visibleStart).toBe(21);
    expect(space().style.height).toBe(21 * postHeight + 'px');
    expect(onScreen()).toBe('42');
    expect(writes).toBe(0);
  });

  test('a time gap that comes and goes with the post before it moves nothing', async () => {
    // Posts 21 and 41 come more than 4 days after the post before them.
    const day = 24 * 60 * 60 * 1000;
    const { stream, push } = mount([0, 0], 60);
    push(0, 120, (index) => new Date(Date.UTC(2026, 0, 1) + (index >= 21 ? 10 * day : 0) + (index >= 41 ? 10 * day : 0)));
    m.redraw.sync();
    await flush();
    jest.spyOn(app.store, 'find').mockImplementation(() => new Promise(() => {}));
    window.scrollY = 45 * postHeight + 2 * timeGapHeight;
    const readerTop = () => container.querySelector('.PostStream-item[data-index="45"]').getBoundingClientRect().top;

    stream._loadNext();
    stream.pagesLoading = 0;
    await flush();

    expect(readerTop()).toBe(0);

    window.scrollY -= 3 * postHeight;
    stream._loadPrevious();
    Object.values(stream.loadPageTimeouts).forEach(clearTimeout);
    stream.pagesLoading = 0;
    await flush();

    expect(readerTop()).toBe(3 * postHeight);
    expect(writes).toBe(0);
  });

  // As in an iframe sized to its content: no scroll events would ever draw the kept posts back.
  test('keeps no space when the window does not scroll', async () => {
    const { stream } = mount([0, 120], 60);
    jest.spyOn(app.store, 'find').mockImplementation(() => new Promise(() => {}));

    stream._loadNext();
    Object.values(stream.loadPageTimeouts).forEach(clearTimeout);
    stream.pagesLoading = 0;
    await flush();

    expect(stream.visibleStart).toBe(41);
    expect(space()).toBeNull();
    expect(stream.keptSpace).toBe(0);
  });

  test('draws kept posts with a time gap in place, without a scroll write', async () => {
    const day = 24 * 60 * 60 * 1000;
    const { stream, push, component } = mount([0, 0], 60);
    push(0, 120, (index) => new Date(Date.UTC(2026, 0, 1) + (index >= 21 ? 10 * day : 0)));
    m.redraw.sync();
    await flush();
    jest.spyOn(app.store, 'find').mockImplementation(() => new Promise(() => {}));
    window.scrollY = 45 * postHeight + timeGapHeight;
    stream._loadNext();
    Object.values(stream.loadPageTimeouts).forEach(clearTimeout);
    stream.pagesLoading = 0;
    await flush();
    // 100 px into post 21, below its time gap.
    window.scrollY = 21 * postHeight + timeGapHeight + 100;

    component.onscroll();
    await flush();

    expect(onScreen()).toBe('21');
    expect(writes).toBe(0);
  });

  test('a jump drops the kept space', async () => {
    const { stream } = await readingOnPastUnloadedPosts();

    stream.goToIndex(100, true);
    m.redraw.sync();

    expect(space()).toBeNull();
  });

  // The reader scrolled into the space of posts 0-40 (a status-bar tap, a scrollbar drag, a fling up).
  async function scrolledIntoTheKeptSpace(index) {
    const mounted = await readingOnPastUnloadedPosts();
    jest.spyOn(mounted.stream, 'goToIndex');
    window.scrollY = index * postHeight + 100;
    writes = 0;
    mounted.component.onscroll();
    await flush();

    return mounted;
  }

  test('draws the kept posts where the reader scrolled to, without a scroll write or a jump', async () => {
    const { stream } = await scrolledIntoTheKeptSpace(30);

    expect(stream.visibleStart).toBe(20);
    expect(stream.visibleEnd).toBe(60);
    expect(space().style.height).toBe(20 * postHeight + 'px');
    expect(onScreen()).toBe('30');
    expect(window.scrollY).toBe(30 * postHeight + 100);
    expect(writes).toBe(0);
    expect(stream.goToIndex).not.toHaveBeenCalled();
  });

  test('keeps the reader at the post they scrolled to when kept posts changed height', async () => {
    const { component } = await readingOnPastUnloadedPosts();
    for (let index = 20; index < 41; index++) grown[index] = -100;
    window.scrollY = 30 * postHeight + 100;
    writes = 0;

    component.onscroll();
    await flush();

    expect(onScreen()).toBe('30');
    expect(writes).toBe(1);
  });

  test('draws the kept posts on screen while a jump is still settling', async () => {
    const { stream, component } = await readingOnPastUnloadedPosts();
    component.settling = true;
    window.scrollY = 30 * postHeight + 100;

    component.onscroll();
    await flush();

    expect(stream.visibleStart).toBe(20);
  });

  test('draws the kept posts of a reader at the top when the jump they were waiting for failed', async () => {
    const { stream, component } = await readingOnPastUnloadedPosts();
    windowOf(() => 800);
    let fail;
    app.store.find.mockImplementation(() => new Promise((_, reject) => (fail = reject)));

    const jump = stream.goToNumber(110);
    window.scrollY = 0;
    component.onscroll();
    fail(new Error('offline'));
    await jump;
    m.redraw.sync();
    await new Promise((resolve) => setTimeout(resolve, 500));

    expect(stream.visibleStart).toBe(0);
    expect(space()).toBeNull();
  });

  test('keeps no space for kept posts that end up below the drawn posts', async () => {
    const { stream } = await scrolledIntoTheKeptSpace(5);

    expect(stream.visibleStart).toBe(0);
    expect(stream.visibleEnd).toBe(40);
    expect(space()).toBeNull();
    expect(stream.keptHeights.size).toBe(0);
    expect(onScreen()).toBe('5');
    expect(writes).toBe(0);
  });

  test('scrolling back down past the drawn posts keeps the space of the ones it leaves', async () => {
    const { stream, component } = await scrolledIntoTheKeptSpace(30);
    const loadNextAt = async (index) => {
      window.scrollY = index * postHeight;
      stream._loadNext();
      Object.values(stream.loadPageTimeouts).forEach(clearTimeout);
      stream.pagesLoading = 0;
      await flush();
      component.onscroll();
      await flush();
    };

    await loadNextAt(58);
    await loadNextAt(78);

    expect(stream.visibleStart).toBe(61);
    expect(space().style.height).toBe(61 * postHeight + 'px');
    expect(onScreen()).toBe('78');
    expect(writes).toBe(0);
  });

  test('loads kept posts that are no longer in the store', async () => {
    const mounted = await readingOnPastUnloadedPosts();
    app.store.remove(app.store.getById('posts', mounted.stream.discussion.postIds()[25]));
    jest.spyOn(mounted.stream, 'loadPage').mockImplementation(() => {});
    window.scrollY = 30 * postHeight;

    mounted.component.onscroll();

    expect(mounted.stream.loadPage).toHaveBeenCalledWith(20, 60);
  });

  test('leaves the window alone while the reader is among drawn posts', async () => {
    const { stream } = await scrolledIntoTheKeptSpace(45);

    expect(stream.visibleStart).toBe(41);
    expect(stream.visibleEnd).toBe(80);
  });

  test('draws past posts kept with no height', async () => {
    const { stream, component } = await readingOnPastUnloadedPosts();
    const hidden = stream.discussion.postIds()[40];
    stream.keptSpace -= stream.keptHeights.get(hidden);
    stream.keptHeights.set(hidden, 0);
    m.redraw.sync();
    await flush();
    window.scrollY = 39 * postHeight + 100;

    component.onscroll();
    await flush();

    expect(onScreen()).toBe('39');
    expect(writes).toBe(0);
  });

  test('leaves a jump that has not settled to move the reader', async () => {
    const { stream, component } = await readingOnPastUnloadedPosts();
    stream.paused = true;
    window.scrollY = 10 * postHeight;

    component.onscroll();

    expect(stream.visibleStart).toBe(41);
  });

  test('corrects nothing when an update was skipped and the reader scrolled on', async () => {
    const { stream, component } = mount([0, 60]);
    window.scrollY = 30 * postHeight;
    const onbeforeupdate = component.onbeforeupdate;
    component.onbeforeupdate = function (...args) {
      onbeforeupdate.apply(this, args);
      return false;
    };
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();
    component.onbeforeupdate = onbeforeupdate;
    window.scrollY = 20 * postHeight;

    m.redraw.sync();
    await flush();

    expect(window.scrollY).toBe(20 * postHeight);
    expect(writes).toBe(0);
  });

  // At the top of the page the browser sends no scroll event for scrolling up, so nothing else would load what is above.
  // jsdom has no layout, so no page or window height either.
  const pageHeight = () =>
    Array.from(container.querySelectorAll('.PostStream-space, .PostStream-item[data-index]')).reduce(
      (sum, item) => sum + item.getBoundingClientRect().height,
      0
    );
  function windowOf(windowHeight) {
    const height = $.fn.height;
    jest.spyOn($.fn, 'height').mockImplementation(function (...args) {
      if (this[0] === window) return windowHeight();
      return this[0] === document ? pageHeight() : height.apply(this, args);
    });
    // As in a browser: the test setup's runs at once, which ScrollListener isn't made for.
    jest.spyOn(window, 'requestAnimationFrame').mockImplementation((callback) => setTimeout(callback, 16));
  }

  test('draws kept posts without unloading posts on screen in a window taller than two pages of posts', async () => {
    const { stream, component } = await readingOnPastUnloadedPosts();
    windowOf(() => 50 * postHeight);
    window.scrollY = 41 * postHeight - 50;

    component.onscroll();
    await flush();

    expect(stream.visibleStart).toBe(30);
    expect(stream.visibleEnd).toBe(80);
  });

  // loadNext() ignores a call within 300 ms of the last, and at the end of the page no scroll event follows it.
  test.each([
    ['loads the next page for a reader at the end of the page', 0, 1],
    ['loads nothing for a reader further up', 2000, 0],
  ])('once a page has arrived, %s', async (_, distance, calls) => {
    const { stream } = mount([0, 60]);
    windowOf(() => 800);
    window.scrollY = pageHeight() - 800 - distance;

    stream.pageArrived = true;
    m.redraw.sync();
    await new Promise((resolve) => setTimeout(resolve, 400));

    expect(stream.loadNext).toHaveBeenCalledTimes(calls);
  });

  // flarum/embed sizes its iframe to the page, so the end of the page is always near.
  test('does not load page after page by itself in a window as tall as its page', async () => {
    const { stream, push } = mount([0, 20], 20);
    windowOf(pageHeight);
    stream.loadNext = () => stream._loadNext();
    const loadRange = jest.spyOn(stream, 'loadRange').mockImplementation(async (from, to) => push(from, to));

    stream.loadNext();
    await new Promise((resolve) => setTimeout(resolve, 1000));

    expect(loadRange).toHaveBeenCalledTimes(1);
  });

  describe('a reader who reached the top while a page was loading', () => {
    async function atTheTopOfALoadedPage(answer) {
      const { stream, push, component } = mount([40, 60]);
      windowOf(() => 800);
      delete stream.loadPrevious;
      stream.visibleStart = 40;
      m.redraw.sync();
      await settled();
      const loadPrevious = jest.spyOn(stream, '_loadPrevious');
      stream.loadPrevious = () => stream._loadPrevious();
      jest.spyOn(stream, 'loadRange').mockImplementation(answer(push));

      stream.loadPrevious();
      await settled();
      // The status-bar tap's own scroll ends at the top, whatever the correction wrote.
      window.scrollY = 0;
      component.onscroll();
      await new Promise((resolve) => setTimeout(resolve, 500));

      return { stream, loadPrevious };
    }

    test('gets the page above it once loading is done', async () => {
      const { stream } = await atTheTopOfALoadedPage((push) => async (from, to) => {
        await new Promise((resolve) => setTimeout(resolve, 50));
        return push(from, to);
      });

      expect(stream.visibleStart).toBe(0);
    });

    test('does not ask again by itself after a page failed to load', async () => {
      const { stream, loadPrevious } = await atTheTopOfALoadedPage(() => async () => {
        await new Promise((resolve) => setTimeout(resolve, 50));
        throw new Error('offline');
      });

      expect(loadPrevious).toHaveBeenCalledTimes(1);
      expect(stream.visibleStart).toBe(20);
    });
  });

  test('keeps the reader in place when a post drawn in the redraw grows in its own hooks', async () => {
    const { stream, push } = mount([20, 60]);
    window.scrollY = 20 * placeholderHeight + 10 * postHeight;
    // As TextFormatter scripts run from CommentPost's oncreate, after PostStream's own onupdate.
    jest.spyOn(CommentPost.prototype, 'oncreate').mockImplementation(() => (grown[10] = 200));

    push(0, 20);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(window.scrollY).toBe(30 * postHeight + 200);
  });

  test('keeps the post being read in place when a post above it is deleted', async () => {
    const { stream, component } = mount([0, 60]);
    window.scrollY = 30 * postHeight;
    const reading = container.querySelector('.PostStream-item[data-index="30"]');

    stream.discussion.removePost(stream.discussion.postIds()[10]);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(reading.getBoundingClientRect().top).toBe(0);
    expect(component.element.contains(reading)).toBe(true);
  });

  test('keeps the post below a placeholder in place as the placeholder grows into its post', async () => {
    const { stream, push } = mount([21, 60]);
    // Post 21 at the top of the screen, the placeholder of post 20 still partly in view above it.
    window.scrollY = 20 * placeholderHeight + 50;

    push(20, 21);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(container.querySelector('.PostStream-item[data-index="21"]').getBoundingClientRect().top).toBe(50);
  });

  test('keeps the reply preview in place when every post is above the screen', async () => {
    const { stream, push } = mount([20, 120], 120);
    // Inside the reply preview below the last post.
    window.scrollY = 20 * placeholderHeight + 100 * postHeight + 200;
    stream.discussion.pushAttributes({ canReply: true });
    m.redraw.sync();
    await flush();
    const reply = () => container.querySelector(`.PostStream-item[data-index="${stream.count()}"]`);
    expect(reply()).not.toBeNull();
    const before = reply().getBoundingClientRect().top;

    push(0, 20);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(reply().getBoundingClientRect().top).toBe(before);
  });

  test('deleting a post in the kept space moves no one, also without asking for it', async () => {
    const { stream } = await readingOnPastUnloadedPosts();
    const reading = container.querySelector('.PostStream-item[data-index="45"]');

    stream.discussion.removePost(stream.discussion.postIds()[10]);
    m.redraw.sync();
    await flush();

    expect(reading.getBoundingClientRect().top).toBe(0);
    expect(writes).toBe(0);
  });

  test('keeps the space of posts unloaded after a deletion by the posts drawn, not by their new indexes', async () => {
    const { stream } = mount([0, 120], 60);
    const [deleted, next] = stream.discussion.postIds().slice(10, 12);
    grown[10] = 700;
    window.scrollY = 45 * postHeight + 700;
    const reading = container.querySelector('.PostStream-item[data-index="45"]');

    stream.discussion.removePost(deleted);
    stream.visibleStart = 41;
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(stream.keptHeights.get(deleted)).toBe(postHeight + 700);
    expect(stream.keptHeights.get(next)).toBe(postHeight);
    expect(reading.getBoundingClientRect().top).toBe(0);
  });

  test('keeps the reply preview in place when the last post grows', async () => {
    const { stream, push } = mount([0, 119], 120);
    stream.discussion.pushAttributes({ canReply: true });
    m.redraw.sync();
    await flush();
    const reply = () => container.querySelector('.PostStream-item[data-index="120"]');
    window.scrollY = 119 * postHeight + placeholderHeight + 50;
    const before = reply().getBoundingClientRect().top;

    push(119, 120);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(reply().getBoundingClientRect().top).toBe(before);
  });

  test('finds the post again when an extension item after it gives it a new element', async () => {
    const { stream, push, component } = mount([20, 60]);
    window.scrollY = 20 * placeholderHeight + 10 * postHeight;
    const reading = container.querySelector('.PostStream-item[data-index="30"]');
    const afterPostItems = component.afterPostItems.bind(component);
    component.afterPostItems = (post, index) => {
      const items = afterPostItems(post, index);
      if (index === 30) items.add('separator', m('div', 'new posts'));
      return items;
    };

    push(0, 20);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(reading.isConnected).toBe(false);
    expect(container.querySelector(`.PostStream-item[data-id="${reading.dataset.id}"]`).getBoundingClientRect().top).toBe(0);
  });

  // As when the scroll listener loads the previous and the next page in one frame.
  test('keeps the first correction when a second redraw follows in the same task', async () => {
    const { stream, push } = mount([20, 60]);
    window.scrollY = 20 * placeholderHeight + 10 * postHeight;

    push(0, 20);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(window.scrollY).toBe(30 * postHeight);
  });

  test('keeps the single root element that extensions of the view expect', () => {
    const { component } = mount([0, 60]);

    expect(component.view().attrs.className).toContain('PostStream');
  });

  // jQuery measures with offset and outerHeight, which the layout stub doesn't cover.
  function measureWithLayout() {
    const offset = $.fn.offset;
    jest.spyOn($.fn, 'offset').mockImplementation(function (...args) {
      if (this[0]?.matches?.('.PostStream-item')) return { top: this[0].getBoundingClientRect().top + window.scrollY, left: 0 };
      return offset.apply(this, args);
    });
    const outerHeight = $.fn.outerHeight;
    jest.spyOn($.fn, 'outerHeight').mockImplementation(function (...args) {
      if (this[0]?.matches?.('.PostStream-item')) return this[0].getBoundingClientRect().height;
      return outerHeight.apply(this, args);
    });
    const height = $.fn.height;
    jest.spyOn($.fn, 'height').mockImplementation(function (...args) {
      return this[0] === window ? 800 : height.apply(this, args);
    });
  }

  test('reports no position while only kept space is on screen', async () => {
    const { stream, component } = await readingOnPastUnloadedPosts();
    measureWithLayout();
    component.updateScrubber();
    const index = stream.index;
    window.scrollY = 10 * postHeight;

    component.updateScrubber();

    expect(stream.index).toBe(index);
    expect(component.computeVisiblePosition().startNumber).toBeUndefined();
  });

  test('does not scroll when posts arrive below the reader', async () => {
    const { stream, push } = mount([0, 40]);
    window.scrollY = 10 * postHeight;

    push(40, 60);
    stream.keepReaderInPlace = true;
    m.redraw.sync();
    await flush();

    expect(writes).toBe(0);
  });

  test('leaves a jump to move the reader', async () => {
    const { stream, push } = mount([20, 60]);
    window.scrollY = 20 * placeholderHeight + 10 * postHeight;

    push(0, 20);
    stream.keepReaderInPlace = true;
    stream.paused = true;
    m.redraw.sync();
    await flush();

    expect(writes).toBe(0);
    expect(stream.keepReaderInPlace).toBe(false);
  });

  test('only corrects redraws the stream asked for', async () => {
    const { stream, push } = mount([20, 60]);
    window.scrollY = 20 * placeholderHeight + 10 * postHeight;

    push(0, 20);
    m.redraw.sync();
    await flush();

    expect(writes).toBe(0);
    expect(stream.scrollAdjustment).toBe(0);
  });
});
