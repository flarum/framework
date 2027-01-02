import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import PostStream from '../../../../src/forum/components/PostStream';
import PostStreamScrubber from '../../../../src/forum/components/PostStreamScrubber';
import PostStreamState from '../../../../src/forum/states/PostStreamState';
import Discussion from '../../../../src/common/models/Discussion';
import Post from '../../../../src/common/models/Post';
import ItemList from '../../../../src/common/utils/ItemList';
import { extend } from '../../../../src/common/extend';
import pageScrollLock from '../../../../src/common/utils/PageScrollLock';
import app from '../../../../src/forum/app';
import m from 'mithril';
import mq from 'mithril-query';
import { jest } from '@jest/globals';

beforeAll(() => bootstrapForum());

describe('PostStream component', () => {
  app.store.pushPayload({
    data: {
      id: '1',
      type: 'discussions',
      attributes: {
        title: 'Discussion title',
      },
      relationships: {
        posts: {
          data: [
            { id: '1', type: 'posts' },
            { id: '2', type: 'posts' },
            { id: '3', type: 'posts' },
            { id: '4', type: 'posts' },
          ],
        },
      },
    },
  });

  app.store.pushPayload({
    data: [
      {
        id: '1',
        type: 'posts',
        attributes: { contentType: 'comment', canEdit: false, createdAt: new Date(), contentHtml: '<strong>Hi</strong>' },
        relationships: { discussion: { data: { type: 'discussions', id: '1' } } },
      },
      {
        id: '2',
        type: 'posts',
        attributes: {
          contentType: 'comment',
          canEdit: false,
          createdAt: new Date(),
          contentHtml: '<strong>Bye</strong>',
        },
        relationships: { discussion: { data: { type: 'discussions', id: '1' } } },
      },
      {
        id: '3',
        type: 'posts',
        attributes: {
          contentType: 'comment',
          canEdit: false,
          createdAt: new Date(),
          contentHtml: '<strong>Hi again</strong>',
        },
        relationships: { discussion: { data: { type: 'discussions', id: '1' } } },
      },
      {
        id: '4',
        type: 'posts',
        attributes: {
          contentType: 'comment',
          canEdit: false,
          createdAt: new Date(),
          contentHtml: '<strong>Bye again</strong>',
        },
        relationships: { discussion: { data: { type: 'discussions', id: '1' } } },
      },
    ],
  });

  const discussion = app.store.getById<Discussion>('discussions', '1');

  it('renders correctly', () => {
    app.boot();

    const postStream = mq(PostStream, {
      stream: new PostStreamState(discussion, app.store.all('posts')),
      discussion,
    });

    expect(postStream).toContainRaw('Hi');
    expect(postStream).toContainRaw('Bye');
    expect(postStream).toContainRaw('Hi again');
    expect(postStream).toContainRaw('Bye again');
  });
});

describe('PostStream scroll anchoring (settling guard)', () => {
  let mockObserveCallbacks: Function[];
  let mockDisconnect: ReturnType<typeof jest.fn>;
  let mockObserve: ReturnType<typeof jest.fn>;
  let originalResizeObserver: typeof globalThis.ResizeObserver;

  beforeEach(() => {
    mockObserveCallbacks = [];
    mockDisconnect = jest.fn();
    mockObserve = jest.fn();

    originalResizeObserver = globalThis.ResizeObserver;

    // @ts-ignore - mock ResizeObserver for JSDOM
    globalThis.ResizeObserver = jest.fn((callback: Function) => {
      mockObserveCallbacks.push(callback);
      return {
        observe: mockObserve,
        unobserve: jest.fn(),
        disconnect: mockDisconnect,
      };
    }) as any;
  });

  afterEach(() => {
    globalThis.ResizeObserver = originalResizeObserver;
  });

  it('creates a ResizeObserver when setupScrollAnchoring is called', () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;

    instance.setupScrollAnchoring();

    expect(globalThis.ResizeObserver).toHaveBeenCalledTimes(1);
    expect(instance.resizeObserver).toBeDefined();
    expect(instance.observedElements).toBeInstanceOf(Set);
  });

  it('disconnects the ResizeObserver when cleanupScrollAnchoring is called', () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;

    instance.setupScrollAnchoring();
    instance.cleanupScrollAnchoring();

    expect(mockDisconnect).toHaveBeenCalledTimes(1);
    expect(instance.resizeObserver).toBeNull();
    expect(instance.observedElements).toBeNull();
  });

  it('observes new PostStream-item elements added to the DOM', () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.getMarginTop = () => 0;

    const container = document.createElement('div');
    const item1 = document.createElement('div');
    item1.className = 'PostStream-item';
    const item2 = document.createElement('div');
    item2.className = 'PostStream-item';
    container.appendChild(item1);
    container.appendChild(item2);
    instance.element = container;

    instance.setupScrollAnchoring();

    expect(mockObserve).toHaveBeenCalledTimes(2);
    expect(instance.observedElements!.size).toBe(2);

    const item3 = document.createElement('div');
    item3.className = 'PostStream-item';
    container.appendChild(item3);

    instance.observeNewPostItems();

    expect(mockObserve).toHaveBeenCalledTimes(3);
    expect(instance.observedElements!.size).toBe(3);
  });

  it('re-scrolls to target post when ResizeObserver fires during settling', () => {
    jest.useFakeTimers();
    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.getMarginTop = () => 60;
    instance.calculatePosition = jest.fn();
    const container = document.createElement('div');
    const item = document.createElement('div');
    item.className = 'PostStream-item';
    item.setAttribute('data-number', '5');
    container.appendChild(item);
    instance.element = container;

    instance.setupScrollAnchoring();
    instance.settling = true;
    instance.settlingTarget = { number: 5 };
    instance.$ = jest.fn((sel: string) => {
      if (sel === '.PostStream-item[data-number=5]') {
        return { length: 1, is: () => false, offset: () => ({ top: 1000 }), outerHeight: () => 100 };
      }
      return { length: 0 };
    });

    const callback = mockObserveCallbacks[0];
    callback([]);

    // Verify the target element was queried for offset calculation
    expect(instance.$).toHaveBeenCalledWith('.PostStream-item[data-number=5]');

    // Verify the stability timer was reset (endSettling will fire after 3s)
    jest.advanceTimersByTime(3000);
    expect(instance.settling).toBe(false);
    expect(instance.calculatePosition).toHaveBeenCalled();

    jest.useRealTimers();
  });

  it('does not re-scroll when ResizeObserver fires outside of settling', () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;
    instance.reScrollToTarget = jest.fn();

    instance.setupScrollAnchoring();

    // settling is false by default after setup
    expect(instance.settling).toBe(false);

    const callback = mockObserveCallbacks[0];
    callback([]);

    expect(instance.reScrollToTarget).not.toHaveBeenCalled();
  });

  it('exits settling mode on user interaction', () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;
    instance.calculatePosition = jest.fn();

    instance.setupScrollAnchoring();
    instance.settling = true;
    instance.settlingTarget = { number: 1 };
    instance.startSettlingListeners();

    expect(instance.settling).toBe(true);
    window.dispatchEvent(new WheelEvent('wheel', { bubbles: true }));

    expect(instance.settling).toBe(false);
    expect(instance.settlingTarget).toBeNull();
    expect(instance.calculatePosition).toHaveBeenCalledTimes(1);
  });

  it('exits settling mode after stability timeout', () => {
    jest.useFakeTimers();
    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;
    instance.calculatePosition = jest.fn();

    instance.setupScrollAnchoring();
    instance.settling = true;
    instance.settlingTarget = { number: 1 };
    instance.resetStabilityTimer();

    expect(instance.settling).toBe(true);
    jest.advanceTimersByTime(3000);

    expect(instance.settling).toBe(false);
    expect(instance.calculatePosition).toHaveBeenCalledTimes(1);
    jest.useRealTimers();
  });
});

describe('PostStream position sync (immediate emit + settling lifecycle)', () => {
  let originalResizeObserver: typeof globalThis.ResizeObserver;

  beforeEach(() => {
    originalResizeObserver = globalThis.ResizeObserver;
    // @ts-ignore
    globalThis.ResizeObserver = jest.fn(() => ({
      observe: jest.fn(),
      unobserve: jest.fn(),
      disconnect: jest.fn(),
    }));
  });

  afterEach(() => {
    globalThis.ResizeObserver = originalResizeObserver;
  });

  it('emits position on programmatic jump without waiting for the stability timer', () => {
    jest.useFakeTimers();

    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;

    const onPositionChange = jest.fn();
    instance.attrs = { onPositionChange };

    instance.computeVisiblePosition = jest.fn(() => ({ startNumber: 3, endNumber: 3 }));
    instance.setupScrollAnchoring();

    instance.calculatePosition(0, { fallbackToTarget: true });

    expect(onPositionChange).toHaveBeenCalledTimes(1);
    expect(onPositionChange).toHaveBeenCalledWith(3, 3, 3);

    // Stability timer also triggers calculatePosition (reconciliation).
    instance.calculatePosition = jest.fn();
    instance.settling = true;
    instance.settlingTarget = { number: 3 };
    instance.resetStabilityTimer();
    jest.advanceTimersByTime(3000);

    expect(instance.calculatePosition).toHaveBeenCalledTimes(1);

    jest.useRealTimers();
  });

  it('does not emit via onscroll while settling', () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false, pagesLoading: 0 };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;
    instance.updateScrubber = jest.fn();
    instance.loadPostsIfNeeded = jest.fn();
    instance.calculatePosition = jest.fn();

    instance.settling = true;

    instance.onscroll(0);

    expect(instance.calculatePosition).not.toHaveBeenCalled();
  });

  it('looks ahead in the direction the reader scrolls, once a jump has settled', () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false, pagesLoading: 0, scrollAdjustment: 0 };
    instance.element = document.createElement('div');
    instance.updateScrubber = jest.fn();
    instance.loadPostsIfNeeded = jest.fn();
    instance.calculatePosition = jest.fn();

    instance.settling = true;
    instance.onscroll(100);
    instance.onscroll(300);
    instance.settling = false;
    instance.onscroll(400);
    instance.onscroll(350);
    instance.onscroll(350);

    expect((instance.loadPostsIfNeeded as jest.Mock).mock.calls).toEqual([
      [100, 0],
      [300, 0],
      [400, 1],
      [350, -1],
      [350, -1],
    ]);
  });

  it("does not count the stream's own scroll adjustments as the reader scrolling", () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false, pagesLoading: 0, scrollAdjustment: 0 };
    instance.element = document.createElement('div');
    instance.updateScrubber = jest.fn();
    instance.loadPostsIfNeeded = jest.fn();
    instance.calculatePosition = jest.fn();

    instance.onscroll(10000);
    instance.onscroll(9900);
    // A page loaded above the reader, and the stream kept them in place.
    instance.stream.scrollAdjustment += 4100;
    instance.onscroll(14000);

    expect((instance.loadPostsIfNeeded as jest.Mock).mock.calls[2]).toEqual([14000, -1]);
  });

  it('does not count the page being moved for the keyboard as the reader scrolling', () => {
    const moved = jest.spyOn(pageScrollLock, 'movedForKeyboard');
    const instance = new (PostStream as any)();
    instance.stream = { paused: false, pagesLoading: 0, scrollAdjustment: 0 };
    instance.element = document.createElement('div');
    instance.updateScrubber = jest.fn();
    instance.loadPostsIfNeeded = jest.fn();
    instance.calculatePosition = jest.fn();

    instance.onscroll(4000);
    instance.onscroll(5000);
    moved.mockReturnValue(true);
    instance.onscroll(4904);
    moved.mockReturnValue(false);
    instance.onscroll(5000);
    moved.mockRestore();

    expect((instance.loadPostsIfNeeded as jest.Mock).mock.calls.slice(1)).toEqual([
      [5000, 1],
      [5000, 1],
    ]);
  });

  it.each([
    ['a jump', (instance: any) => instance.scrollToItem($(instance.element), false, true)],
    ['settling', (instance: any) => instance.reScrollToTarget()],
  ])('makes the post the place the page goes back to: %s', async (_, scroll) => {
    const scrolled: string[] = [];
    const scrollTop = jest.spyOn($.fn, 'scrollTop').mockImplementation(function (this: JQuery, value?: any) {
      if (value === undefined) return 0;
      scrolled.push('scrolled');
      return this;
    } as any);
    const remember = jest.spyOn(pageScrollLock, 'rememberPlace').mockImplementation(() => void scrolled.push('remembered'));
    const instance = new (PostStream as any)();
    instance.stream = { paused: true, loadPromise: Promise.resolve() };
    instance.element = document.createElement('div');
    instance.element.dataset.index = '0';
    document.body.append(instance.element);
    instance.settlingTarget = { number: 1 };
    instance.$settlingTargetItem = () => $(instance.element);
    ['updateScrubber', 'loadPostsIfNeeded', 'calculatePosition', 'beginSettling'].forEach((method) => (instance[method] = jest.fn()));

    await scroll(instance);

    scrollTop.mockRestore();
    remember.mockRestore();
    instance.element.remove();

    expect(scrolled.length).toBeGreaterThan(0);
    expect(scrolled.join()).toMatch(/^(scrolled,remembered,?)+$/);
  });

  it('endSettling calls calculatePosition for reconciliation', () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;
    instance.calculatePosition = jest.fn();

    instance.setupScrollAnchoring();
    instance.settling = true;
    instance.settlingTarget = { number: 1 };
    instance.startSettlingListeners();

    instance.endSettling();

    expect(instance.settling).toBe(false);
    expect(instance.calculatePosition).toHaveBeenCalledTimes(1);
  });

  it('does not emit position when cleanupScrollAnchoring is called while settling', () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;

    const onPositionChange = jest.fn();
    instance.attrs = { onPositionChange };

    instance.setupScrollAnchoring();
    instance.settling = true;
    instance.settlingTarget = { number: 5 };
    instance.startSettlingListeners();

    instance.cleanupScrollAnchoring();

    expect(onPositionChange).not.toHaveBeenCalled();
    expect(instance.settling).toBe(false);
  });

  it('tells the rest of the page while it is settling', () => {
    jest.useFakeTimers();

    const instance = new (PostStream as any)();
    instance.stream = { paused: false, settling: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;
    instance.calculatePosition = jest.fn();
    instance.setupScrollAnchoring();

    instance.beginSettling({ number: 1 });
    expect(instance.stream.settling).toBe(true);
    window.dispatchEvent(new Event('wheel'));
    expect(instance.stream.settling).toBe(false);

    instance.beginSettling({ number: 2 });
    instance.cleanupScrollAnchoring();
    expect(instance.stream.settling).toBe(false);

    jest.useRealTimers();
  });

  it('does not leak wheel listeners on consecutive beginSettling calls', () => {
    jest.useFakeTimers();

    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;
    instance.calculatePosition = jest.fn();

    const addSpy = jest.spyOn(window, 'addEventListener');
    const removeSpy = jest.spyOn(window, 'removeEventListener');

    instance.setupScrollAnchoring();

    instance.beginSettling({ number: 1 });
    const wheelAddsAfterFirst = addSpy.mock.calls.filter((c) => c[0] === 'wheel').length;

    instance.beginSettling({ number: 2 });
    const wheelAddsAfterSecond = addSpy.mock.calls.filter((c) => c[0] === 'wheel').length;
    const wheelRemovesAfterSecond = removeSpy.mock.calls.filter((c) => c[0] === 'wheel').length;

    expect(wheelAddsAfterSecond - wheelAddsAfterFirst).toBe(1);
    expect(wheelRemovesAfterSecond).toBeGreaterThanOrEqual(1);

    const netListeners = wheelAddsAfterSecond - wheelRemovesAfterSecond;
    expect(netListeners).toBe(1);

    instance.stopSettlingListeners();
    addSpy.mockRestore();
    removeSpy.mockRestore();

    jest.useRealTimers();
  });

  it('falls back to settlingTarget.number when all visible items are loading placeholders', () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;

    const onPositionChange = jest.fn();
    instance.attrs = { onPositionChange };

    instance.computeVisiblePosition = jest.fn(() => ({ startNumber: undefined, endNumber: undefined }));
    instance.settlingTarget = { number: 7 };

    instance.calculatePosition(0, { fallbackToTarget: true });

    expect(onPositionChange).toHaveBeenCalledWith(7, undefined, 7);
  });

  it('skips emit for reply targets when no loaded post is visible', () => {
    const instance = new (PostStream as any)();
    instance.stream = { paused: false };
    instance.element = document.createElement('div');
    instance.getMarginTop = () => 0;

    const onPositionChange = jest.fn();
    instance.attrs = { onPositionChange };

    instance.computeVisiblePosition = jest.fn(() => ({ startNumber: undefined, endNumber: undefined }));
    instance.settlingTarget = { index: 99, reply: true };

    instance.calculatePosition(0, { fallbackToTarget: true });

    expect(onPositionChange).not.toHaveBeenCalled();
  });

  it('resolveTargetStartNumber returns the post number for number targets', () => {
    const instance = new (PostStream as any)();
    instance.settlingTarget = { number: 42 };
    instance.$ = jest.fn();

    expect(instance.resolveTargetStartNumber()).toBe(42);
  });

  it('resolveTargetStartNumber reads data-number from DOM for index targets', () => {
    const instance = new (PostStream as any)();
    instance.settlingTarget = { index: 5 };
    instance.$ = jest.fn(() => ({ data: () => 10 }));

    expect(instance.resolveTargetStartNumber()).toBe(10);
  });

  it('resolveTargetStartNumber returns undefined for index targets pointing to unloaded posts', () => {
    const instance = new (PostStream as any)();
    instance.settlingTarget = { index: 5 };
    instance.$ = jest.fn(() => ({ data: () => undefined }));

    expect(instance.resolveTargetStartNumber()).toBeUndefined();
  });

  it('resolveTargetStartNumber returns undefined for reply targets', () => {
    const instance = new (PostStream as any)();
    instance.settlingTarget = { index: 99, reply: true };
    instance.$ = jest.fn();

    expect(instance.resolveTargetStartNumber()).toBeUndefined();
  });

  it('resolveTargetStartNumber returns undefined when settlingTarget is null', () => {
    const instance = new (PostStream as any)();
    instance.settlingTarget = null;

    expect(instance.resolveTargetStartNumber()).toBeUndefined();
  });
});

describe('PostStream jump position', () => {
  const postHeight = 100;
  const viewport = 800;
  const originalInnerHeight = window.innerHeight;
  let nextId = 3000;
  let container: HTMLElement;
  let onPositionChange: jest.Mock;
  let shown: boolean;
  let scrubber: any;

  function seed(postCount: number, loaded: number) {
    const base = nextId;
    nextId += postCount + 1;

    const discussionId = String(base);
    const postIds = Array.from({ length: postCount }, (_, i) => String(base + 1 + i));

    app.store.pushPayload({
      data: {
        id: discussionId,
        type: 'discussions',
        attributes: { title: 'Discussion title' },
        relationships: { posts: { data: postIds.map((id) => ({ id, type: 'posts' })) } },
      },
    });

    app.store.pushPayload({
      data: postIds.map((id, i) => ({
        id,
        type: 'posts',
        attributes: { number: i + 1, contentType: 'comment', canEdit: false, createdAt: new Date(), contentHtml: `<p>Post ${i + 1}</p>` },
        relationships: { discussion: { data: { id: discussionId, type: 'discussions' } } },
      })),
    });

    const discussion = app.store.getById<Discussion>('discussions', discussionId)!;
    const stream = new PostStreamState(discussion, []);
    stream.reset(0, loaded);
    stream.loadNext = jest.fn();
    stream.loadPrevious = jest.fn();

    return { discussion, stream };
  }

  function mount(discussion: Discussion, stream: PostStreamState, withScrubber = false): any {
    let vnode: any;
    let scrubberVnode: any;
    container = document.createElement('div');
    document.body.appendChild(container);
    onPositionChange = jest.fn();
    shown = true;
    // The scrubber comes first, as the page sidebar does.
    m.mount(container, {
      view: () =>
        shown && [
          withScrubber && (scrubberVnode = m(PostStreamScrubber, { stream })),
          (vnode = m(PostStream, { discussion, stream, onPositionChange })),
        ],
    });

    scrubber = scrubberVnode?.state;
    const instance = vnode.state;
    instance.getMarginTop = () => 0;

    return instance;
  }

  // Stacks the rendered items, postHeight apart, and clamps scrolling to the
  // end of the page as a browser does. Items no longer in the page measure 0.
  // The page ends by window.innerHeight, which a phone's toolbar changes.
  function layOut(headerHeight = 0) {
    const items = () => Array.from(container.querySelectorAll('.PostStream-item'));
    const pageHeight = () => headerHeight + items().length * postHeight;
    const isViewport = (el: any) => el === window || el === document || el === document.documentElement || el === document.body;

    jest.spyOn($.fn, 'offset').mockImplementation(function (this: JQuery) {
      const i = items().indexOf(this[0] as Element);

      return { top: i < 0 ? 0 : headerHeight + i * postHeight, left: 0 };
    } as any);
    jest.spyOn($.fn, 'outerHeight').mockImplementation(function (this: JQuery) {
      if ((this[0] as Element)?.classList?.contains('Scrubber-scrollbar')) return viewport;

      return items().includes(this[0] as Element) ? postHeight : 0;
    } as any);
    jest.spyOn($.fn, 'height').mockImplementation(function (this: JQuery) {
      if (this[0] === (window as any)) return viewport;

      return this[0] === (document as any) ? pageHeight() : postHeight;
    } as any);
    jest.spyOn($.fn, 'scrollTop').mockImplementation(function (this: JQuery, value?: number) {
      if (value === undefined) return window.scrollY;
      if (isViewport(this[0])) window.scrollY = Math.min(Math.max(0, value), pageHeight() - window.innerHeight);

      return this;
    } as any);
  }

  const emitted = () => onPositionChange.mock.calls.map((call) => call[0]);

  // goToNumber() leaves a redraw queued, which would run during the next test.
  async function finishQueuedRedraws() {
    const probe = document.createElement('div');

    await new Promise<void>((resolve) => {
      m.mount(probe, { view: () => m('div', { onupdate: () => resolve() }) });
      m.redraw();
    });
    m.mount(probe, null);
  }

  beforeEach(async () => {
    window.innerHeight = viewport;
    if (!app.session) app.boot();
    await finishQueuedRedraws();
  });

  afterEach(() => {
    m.mount(container, null);
    container.remove();
    jest.restoreAllMocks();
    window.innerHeight = originalInnerHeight;
    window.scrollY = 0;
  });

  // The test env's synchronous requestAnimationFrame overflows jQuery's scheduler.
  function applyAnimationsAtOnce() {
    jest.spyOn($.fn, 'animate').mockImplementation(function (this: JQuery, style: any) {
      return this.css(style);
    } as any);
  }

  // The toggle shown on phones, then the handle's info shown on desktop.
  const readouts = () => Array.from(container.querySelectorAll('.Scrubber-index'), (element) => element.textContent);
  const scrubberHeight = (part: string) => parseFloat((container.querySelector(`.Scrubber-${part}`) as HTMLElement).style.height);
  const pageEnd = () => container.querySelectorAll('.PostStream-item').length * postHeight - window.innerHeight;

  // Jumps to a post that isn't loaded, with redraws while its page is being fetched.
  async function jumpWithEarlyRedraws(postCount: number, number: number) {
    const { discussion, stream } = seed(postCount, 20);
    const instance = mount(discussion, stream, true);
    layOut();
    applyAnimationsAtOnce();

    const page = discussion.postIds().slice(postCount - 20).map((id) => app.store.getById<Post>('posts', id));
    let respond!: () => void;
    jest.spyOn(app.store, 'find').mockReturnValue(new Promise((resolve) => (respond = () => resolve(page))) as any);
    const scrollToItem = jest.spyOn(instance, 'scrollToItem');

    const jump = stream.goToNumber(number, true);
    m.redraw.sync();
    m.redraw.sync();
    respond();
    await jump;
    m.redraw.sync();
    // The scrubber's update is queued before this resolves.
    await scrollToItem.mock.results[0].value;

    return instance;
  }

  it('highlights the target when the stream redraws while its post is loading', async () => {
    await jumpWithEarlyRedraws(60, 50);

    expect(Array.from(container.querySelectorAll('.flash'), (item) => item.getAttribute('data-number'))).toEqual(['50']);
  });

  it('animates the scrubber once when the stream redraws while the post is loading', async () => {
    await jumpWithEarlyRedraws(60, 50);

    const animated = ($.fn.animate as unknown as jest.Mock).mock.contexts;
    expect(animated.filter((context: any) => context.is('.Scrubber-before'))).toHaveLength(1);
  });

  it('shows the target on the scrubber when the stream redraws while its post is loading', async () => {
    await jumpWithEarlyRedraws(60, 50);

    // Post 50 is the tenth of the loaded page, posts 41 to 60.
    expect(window.scrollY).toBe(900);
    expect(readouts()).toEqual(['50', '50']);
    // 49 posts above the handle, each 1/60 of the track.
    expect(scrubberHeight('before')).toBeCloseTo((49 * 100) / 60);
  });

  it('shows the target on the scrubber when the discussion ends before it can reach the top', async () => {
    await jumpWithEarlyRedraws(60, 60);

    expect(window.scrollY).toBe(pageEnd());
    expect(readouts()).toEqual(['60', '60']);
    expect(scrubberHeight('after')).toBeCloseTo(0);
  });

  // Runs the scroll handlers in page order: the scrubber's comes first, so it
  // shows a position only once a second event follows.
  function handleScroll(instance: any, ...positions: number[]) {
    positions.forEach((position) => {
      window.scrollY = position;
      scrubber.scrollListener.update();
      instance.onscroll();
    });
  }

  it('keeps showing a target that cannot reach the top when the page scrolls while the jump settles', async () => {
    const instance = await jumpWithEarlyRedraws(60, 60);

    handleScroll(instance, pageEnd(), pageEnd());

    expect(readouts()).toEqual(['60', '60']);
    expect(scrubberHeight('after')).toBeCloseTo(0);
  });

  it('keeps showing the target when the browser briefly reports its position beyond the end of the page', async () => {
    const instance = await jumpWithEarlyRedraws(60, 60);

    // As Safari on iOS does. Post 60 is at 1900; a fraction less leaves post 59 first in the viewport.
    handleScroll(instance, pageEnd(), 1899.9, pageEnd());

    expect(readouts()).toEqual(['60', '60']);
  });

  it('follows the page once the target is scrolled out of view while the jump settles', async () => {
    const instance = await jumpWithEarlyRedraws(60, 60);

    // Halfway through post 43, the third of the loaded page, as by dragging the browser's scrollbar.
    handleScroll(instance, 250, 250);

    expect(readouts()).toEqual(['43', '43']);
  });

  it.each([
    { target: 50, scrollY: 650, shows: '47' },
    { target: 60, scrollY: 1150, shows: '52' },
  ])('follows the page once it moves while target $target is still in view', async ({ target, scrollY, shows }) => {
    const instance = await jumpWithEarlyRedraws(60, target);

    handleScroll(instance, scrollY, scrollY);

    expect(readouts()).toEqual([shows, shows]);
  });

  it("keeps showing and naming the target at the end of the page when a phone's browser hides its toolbar", async () => {
    const instance = await jumpWithEarlyRedraws(60, 60);

    window.innerHeight = viewport + 60;
    handleScroll(instance, pageEnd(), pageEnd());
    instance.endSettling();

    expect(readouts()).toEqual(['60', '60']);
    expect(emitted().pop()).toBe(60);
  });

  it('keeps showing and naming the target at the end of the page when pinch zoom shrinks window.innerHeight', async () => {
    const instance = await jumpWithEarlyRedraws(60, 60);
    const end = pageEnd();

    window.innerHeight = viewport / 2;
    handleScroll(instance, end, end);
    instance.endSettling();

    expect(readouts()).toEqual(['60', '60']);
    expect(emitted().pop()).toBe(60);
  });

  it('skips a post with less than a pixel left in the viewport once the jump has settled', async () => {
    const instance = await jumpWithEarlyRedraws(60, 50);

    instance.endSettling();
    handleScroll(instance, 899.5, 899.5);

    expect(readouts()).toEqual(['50', '50']);
  });

  it('keeps showing the target when a layout shift moves it and the browser rounds the scroll position', async () => {
    const instance = await jumpWithEarlyRedraws(60, 50);

    layOut(200);
    instance.reScrollToTarget();
    expect(window.scrollY).toBe(1100);
    handleScroll(instance, 1099.5, 1099.5);

    expect(readouts()).toEqual(['50', '50']);
  });

  it('keeps showing the target when the stream scrolls the page for posts loaded above it', async () => {
    const instance = await jumpWithEarlyRedraws(60, 50);

    instance.stream.visibleStart = 20;
    m.redraw.sync();
    handleScroll(instance, 2899.5, 2899.5);

    expect(readouts()).toEqual(['50', '50']);
  });

  it('follows the viewport, not the reply placeholder, when the page scrolls while a reply jump settles', async () => {
    const { discussion, stream } = seed(60, 20);
    stream.reset(40, 60);
    jest.spyOn(discussion, 'canReply').mockReturnValue(true);
    jest.spyOn((app as any).composer, 'computedHeight').mockReturnValue(0);
    const instance = mount(discussion, stream);
    layOut();

    stream.targetPost = { index: 59, reply: true };
    await instance.scrollToItem(instance.$replyItem(), false, true, true);
    expect(window.scrollY).toBe(pageEnd());
    instance.onscroll();

    // The viewport starts right at the end of post 53; the placeholder would give 61.
    expect(stream.index).toBe(54);
  });

  it('names the target when the loaded posts end before it can reach the top', async () => {
    const { discussion, stream } = seed(60, 20);
    const instance = mount(discussion, stream);
    layOut();

    stream.targetPost = { number: 20 };
    await instance.scrollToNumber(20, false);

    expect(emitted()).toEqual([20]);
  });

  it('keeps naming the target once settled when the discussion ends below it', async () => {
    const { discussion, stream } = seed(20, 20);
    const instance = mount(discussion, stream);
    layOut();

    stream.targetPost = { number: 18 };
    await instance.scrollToNumber(18, false);
    instance.endSettling();

    expect(new Set(emitted())).toEqual(new Set([18]));
  });

  it('names the post in view once the reader has scrolled away from the target', async () => {
    const { discussion, stream } = seed(20, 20);
    const instance = mount(discussion, stream);
    layOut();

    stream.targetPost = { number: 18 };
    await instance.scrollToNumber(18, false);
    window.scrollY = 500;
    window.dispatchEvent(new Event('wheel'));

    expect(emitted().pop()).toBe(6);
  });

  it('names a target routed as a string by the same number the viewport gives once settled', async () => {
    const { discussion, stream } = seed(60, 20);
    const instance = mount(discussion, stream);
    layOut();

    stream.targetPost = { number: '20' as any };
    await instance.scrollToNumber('20', false);
    stream.visibleEnd = 40;
    m.redraw.sync();
    window.scrollY = 1900;
    instance.endSettling();

    expect(new Set(emitted())).toEqual(new Set([20]));
  });

  it('names no position once the stream is removed during a jump', async () => {
    const { discussion, stream } = seed(60, 20);
    const instance = mount(discussion, stream);
    layOut();

    stream.targetPost = { number: 20 };
    const jump = instance.scrollToNumber(20, false);
    m.mount(container, null);
    await jump;
    window.dispatchEvent(new Event('wheel'));

    expect(emitted()).toEqual([]);
  });

  it('names no position when the jump redraws the stream away', async () => {
    const { discussion, stream } = seed(60, 20);
    const instance = mount(discussion, stream);
    layOut();

    stream.targetPost = { number: 20 };
    const jump = instance.scrollToNumber(20, false);
    shown = false;
    await jump;
    window.dispatchEvent(new Event('wheel'));

    expect(emitted()).toEqual([]);
  });

  it('leaves the page to the newer jump when an older one finishes loading', async () => {
    const { discussion, stream } = seed(60, 40);
    const instance = mount(discussion, stream);
    layOut();

    let finishOlder!: () => void;
    stream.paused = true;
    stream.loadPromise = new Promise((resolve) => (finishOlder = resolve));
    stream.targetPost = { index: 9 };
    const older = instance.scrollToItem(instance.$('[data-index=9]'), false, true);

    let finishNewer!: () => void;
    stream.loadPromise = new Promise((resolve) => (finishNewer = resolve));
    stream.targetPost = { index: 19 };
    const newer = instance.scrollToItem(instance.$('[data-index=19]'), false, true);

    finishOlder();
    await older;
    expect(stream.paused).toBe(true);
    expect(emitted()).toEqual([]);

    finishNewer();
    await newer;
    expect(window.scrollY).toBe(1900);
    expect(stream.index).toBe(20);
    expect(emitted()).toEqual([20]);
  });
});

describe('PostStream.afterPostItems', () => {
  /**
   * The store is shared and never reset, so every discussion here claims its
   * own id range. Seeding happens inside the tests rather than in the describe
   * body, because describe bodies all run before any test does -- pushing at
   * that point would put these posts into `app.store.all('posts')` for the
   * tests further up the file.
   */
  let nextId = 100;

  function seed(postCount: number, loadedOffsets: number[], withFirstPost = false) {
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
          ...(withFirstPost ? { firstPost: { data: { id: postIds[0], type: 'posts' } } } : {}),
        },
      },
    });

    app.store.pushPayload({
      data: loadedOffsets.map((offset) => ({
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

    const discussion = app.store.getById<Discussion>('discussions', discussionId)!;
    const stream = new PostStreamState(discussion, []);

    // `show()` derives the window from the posts it is handed, which cannot
    // describe a hole. Setting it directly is what leaves the unloaded posts
    // in view as placeholders.
    stream.reset(0, postCount);

    return { discussion, stream, postIds };
  }

  function render(discussion: Discussion, stream: PostStreamState) {
    return mq(PostStream, { discussion, stream });
  }

  const original = PostStream.prototype.afterPostItems;

  afterEach(() => {
    PostStream.prototype.afterPostItems = original;
  });

  it('adds nothing to the stream when no extension has extended it', () => {
    const { discussion, stream } = seed(3, [0, 1, 2]);

    expect(render(discussion, stream)).not.toHaveElement('.PostStream-afterPost');
  });

  it('returns an empty ItemList by default', () => {
    const { discussion } = seed(1, [0]);
    const post = app.store.getById<Post>('posts', discussion.postIds()[0])!;
    const items = PostStream.prototype.afterPostItems.call(null, post, 0);

    expect(items).toBeInstanceOf(ItemList);
    expect(items.toArray()).toHaveLength(0);
  });

  it('renders an extension item after every loaded post', () => {
    extend(PostStream.prototype, 'afterPostItems', function (items: ItemList<any>) {
      items.add('advert', m('div', { className: 'TestAfterPost' }, 'An advert'));
    });

    const { discussion, stream } = seed(3, [0, 1, 2]);
    const rendered = render(discussion, stream);

    expect(rendered.find('.PostStream-afterPost')).toHaveLength(3);
    expect(rendered.find('.TestAfterPost')).toHaveLength(3);
    expect(rendered).toContainRaw('An advert');
  });

  it('is passed the post and its index in the discussion', () => {
    const seen: Array<[string, number]> = [];

    extend(PostStream.prototype, 'afterPostItems', function (items: ItemList<any>, post: Post, index: number) {
      seen.push([post.id()!, index]);
    });

    const { discussion, stream, postIds } = seed(3, [0, 1, 2]);
    render(discussion, stream);

    expect(seen).toEqual([
      [postIds[0], 0],
      [postIds[1], 1],
      [postIds[2], 2],
    ]);
  });

  it('numbers the index from the discussion, not from the loaded page', () => {
    const seen: number[] = [];

    extend(PostStream.prototype, 'afterPostItems', function (items: ItemList<any>, post: Post, index: number) {
      seen.push(index);
    });

    const { discussion, stream } = seed(6, [3, 4, 5]);
    // The window starts part-way into the discussion, which is what makes the
    // two numbering schemes disagree.
    stream.reset(3, 6);
    render(discussion, stream);

    expect(seen).toEqual([3, 4, 5]);
  });

  it('is not called for posts that have not loaded yet', () => {
    // Recorded without dereferencing: `extend` runs the callback inside a
    // try/catch, so a `post.id()` that threw on a placeholder would be
    // swallowed and leave this list looking correct.
    const seen: Array<Post | null | undefined> = [];

    extend(PostStream.prototype, 'afterPostItems', function (items: ItemList<any>, post: Post | null) {
      seen.push(post);
      items.add('advert', m('div', { className: 'TestAfterPost' }, 'An advert'));
    });

    const { discussion, stream, postIds } = seed(4, [0, 2]);
    const rendered = render(discussion, stream);

    expect(seen.map((post) => post?.id() ?? null)).toEqual([postIds[0], postIds[2]]);
    expect(rendered.find('.PostStream-afterPost')).toHaveLength(2);
  });

  it('renders alongside afterFirstPostItems rather than displacing it', () => {
    extend(PostStream.prototype, 'afterPostItems', function (items: ItemList<any>) {
      items.add('advert', m('div', { className: 'TestAfterPost' }, 'An advert'));
    });

    const originalFirst = PostStream.prototype.afterFirstPostItems;
    extend(PostStream.prototype, 'afterFirstPostItems', function (items: ItemList<any>) {
      items.add('blurb', m('div', { className: 'TestAfterFirstPost' }, 'A blurb'));
    });

    try {
      const { discussion, stream } = seed(2, [0, 1], true);
      const rendered = render(discussion, stream);

      expect(rendered.find('.PostStream-afterFirstPost')).toHaveLength(1);
      expect(rendered.find('.PostStream-afterPost')).toHaveLength(2);
      expect(rendered).toContainRaw('A blurb');
      expect(rendered).toContainRaw('An advert');
    } finally {
      PostStream.prototype.afterFirstPostItems = originalFirst;
    }
  });

  it('only has article children in the feed, including the reply placeholder', () => {
    const { discussion, stream } = seed(2, [0, 1]);
    jest.spyOn(discussion, 'canReply').mockReturnValue(true);
    const rendered = render(discussion, stream);

    expect(rendered).toHaveElement('.ReplyPlaceholder');

    expect(rendered).toHaveElement('.PostStream[role=feed]');

    const children = rendered.find('.PostStream > *') as any[];
    expect(children.length).toBeGreaterThan(0);
    expect(children.every((child: any) => child.getAttribute('role') === 'article')).toBe(true);
  });
});

describe('PostStream reply placeholder', () => {
  let nextId = 500;

  function seed(postCount = 2) {
    const base = nextId;
    nextId += postCount + 1;

    const discussionId = String(base);
    const postIds = Array.from({ length: postCount }, (_, i) => String(base + 1 + i));

    app.store.pushPayload({
      data: {
        id: discussionId,
        type: 'discussions',
        attributes: { title: 'Discussion title' },
        relationships: { posts: { data: postIds.map((id) => ({ id, type: 'posts' })) } },
      },
    });

    app.store.pushPayload({
      data: postIds.map((id, i) => ({
        id,
        type: 'posts',
        attributes: { number: i + 1, contentType: 'comment', canEdit: false, createdAt: new Date(), contentHtml: `<p>Post ${id}</p>` },
        relationships: { discussion: { data: { id: discussionId, type: 'discussions' } } },
      })),
    });

    const discussion = app.store.getById<Discussion>('discussions', discussionId)!;
    const stream = new PostStreamState(discussion, []);
    stream.reset(0, postCount);

    return { discussion, stream };
  }

  function endItemsOf(discussion: Discussion, stream: PostStreamState): ItemList<any> {
    const instance = new (PostStream as any)();
    instance.discussion = discussion;
    instance.stream = stream;

    return instance.endItems();
  }

  const originalEndItems = PostStream.prototype.endItems;
  let originalUser: any;
  let container: HTMLElement | undefined;

  function mount(discussion: Discussion, stream: PostStreamState, attrs = {}): any {
    let vnode: any;
    container = document.createElement('div');
    document.body.appendChild(container);
    m.mount(container, { view: () => (vnode = m(PostStream, { discussion, stream, ...attrs })) });

    return vnode.state;
  }

  beforeAll(() => {
    if (!app.session) app.boot();
  });

  beforeEach(() => {
    originalUser = app.session.user;
  });

  afterEach(() => {
    PostStream.prototype.endItems = originalEndItems;
    app.session.user = originalUser;
    jest.restoreAllMocks();

    if (container) {
      m.mount(container, null);
      container.remove();
      container = undefined;
    }
  });

  it('renders the placeholder in a trailing article wrapper, as themes expect', () => {
    const { discussion, stream } = seed(2);
    jest.spyOn(discussion, 'canReply').mockReturnValue(true);

    const rendered = render(discussion, stream);
    const children = rendered.find('.PostStream > *') as any[];
    const last = children[children.length - 1];

    expect(children).toHaveLength(3);
    // The wrapper's oncreate fade-in is part of the default markup too.
    expect(last.className).toBe('PostStream-item fadeIn');
    expect(last.getAttribute('role')).toBe('article');
    expect(last.getAttribute('data-index')).toBe('2');
    expect(last.children).toHaveLength(1);
    expect(last.children[0].classList.contains('ReplyPlaceholder')).toBe(true);
    expect(rendered.find('.ReplyPlaceholder')).toHaveLength(1);
  });

  it('adds the placeholder to endItems as "reply" at priority -100', () => {
    const { discussion, stream } = seed(2);
    jest.spyOn(discussion, 'canReply').mockReturnValue(true);

    const items = endItemsOf(discussion, stream);

    expect(items.has('reply')).toBe(true);
    expect(items.getPriority('reply')).toBe(-100);
    expect(items.get('reply').key).toBe('reply');
    expect(items.get('reply').attrs['data-index']).toBe(2);
  });

  it('offers the placeholder to guests', () => {
    const { discussion, stream } = seed(2);
    app.session.user = null;
    jest.spyOn(discussion, 'canReply').mockReturnValue(false);

    expect(endItemsOf(discussion, stream).has('reply')).toBe(true);
  });

  it('leaves the placeholder out for a signed-in user who cannot reply', () => {
    const { discussion, stream } = seed(2);
    app.session.user = { id: () => '1' } as any;
    jest.spyOn(discussion, 'canReply').mockReturnValue(false);

    expect(endItemsOf(discussion, stream).has('reply')).toBe(false);
    expect(render(discussion, stream)).not.toHaveElement('.ReplyPlaceholder');
  });

  it('renders extension items at the default priority above the placeholder and lower ones below it', () => {
    const { discussion, stream } = seed(2);
    jest.spyOn(discussion, 'canReply').mockReturnValue(true);

    extend(PostStream.prototype, 'endItems', function (items: ItemList<any>) {
      items.add('above', m('div', { className: 'PostStream-item TestAbove', key: 'above', role: 'article' }));
      items.add('below', m('div', { className: 'PostStream-item TestBelow', key: 'below', role: 'article' }), -200);
    });

    const children = render(discussion, stream).find('.PostStream > *') as any[];
    const order = children
      .slice(-3)
      .map((child: any) =>
        child.classList.contains('TestAbove')
          ? 'above'
          : child.classList.contains('TestBelow')
          ? 'below'
          : child.querySelector('.ReplyPlaceholder')
          ? 'reply'
          : '?'
      );

    expect(order).toEqual(['above', 'reply', 'below']);
  });

  it('lets an extension remove the placeholder', () => {
    const { discussion, stream } = seed(2);
    jest.spyOn(discussion, 'canReply').mockReturnValue(true);

    extend(PostStream.prototype, 'endItems', function (items: ItemList<any>) {
      items.remove('reply');
    });

    expect(render(discussion, stream)).not.toHaveElement('.ReplyPlaceholder');
  });

  it('does not render the placeholder when not viewing the end', () => {
    const { discussion, stream } = seed(4);
    jest.spyOn(discussion, 'canReply').mockReturnValue(true);
    stream.reset(0, 2);

    expect(render(discussion, stream)).not.toHaveElement('.ReplyPlaceholder');
  });

  describe('reply navigation', () => {
    function replyItem(): Element {
      return container!.querySelector('.ReplyPlaceholder')!.closest('.PostStream-item')!;
    }

    function addBelowReply() {
      extend(PostStream.prototype, 'endItems', function (items: ItemList<any>) {
        items.add('below', m('div', { className: 'PostStream-item TestBelow', key: 'below', role: 'article' }), -200);
      });
    }

    function flashedByReplyJump(instance: any): Element | undefined {
      instance.scrollToItem = jest.fn();
      instance.flashItem = jest.fn();
      instance.scrollToIndex(instance.stream.count(), false, true);

      return (instance.flashItem as jest.Mock<any>).mock.calls[0]?.[0]?.[0];
    }

    function scrolledToBySettling(instance: any): Element | undefined {
      const seen: Element[] = [];
      const offset = jest.spyOn($.fn, 'offset').mockImplementation(function (this: JQuery) {
        seen.push(this[0]);
        return { top: 0, left: 0 };
      } as any);

      instance.getMarginTop = () => 0;
      instance.settlingTarget = { index: instance.stream.count(), reply: true };
      instance.reScrollToTarget();
      offset.mockRestore();

      return seen[0];
    }

    it('jumps to the placeholder', () => {
      const { discussion, stream } = seed(2);
      jest.spyOn(discussion, 'canReply').mockReturnValue(true);
      const instance = mount(discussion, stream);

      expect(flashedByReplyJump(instance)).toBe(replyItem());
    });

    it('jumps to the placeholder when an extension renders an item below it', () => {
      addBelowReply();
      const { discussion, stream } = seed(2);
      jest.spyOn(discussion, 'canReply').mockReturnValue(true);
      const instance = mount(discussion, stream);

      expect(container!.querySelector('.PostStream > :last-child')!.classList.contains('TestBelow')).toBe(true);
      expect(flashedByReplyJump(instance)).toBe(replyItem());
    });

    it('keeps the placeholder in place while settling when an extension renders an item below it', () => {
      addBelowReply();
      const { discussion, stream } = seed(2);
      jest.spyOn(discussion, 'canReply').mockReturnValue(true);
      const instance = mount(discussion, stream);

      expect(scrolledToBySettling(instance)).toBe(replyItem());
    });

    it('keeps the placeholder aligned with the composer while settling when an extension renders an item below it', () => {
      addBelowReply();
      const { discussion, stream } = seed(2);
      jest.spyOn(discussion, 'canReply').mockReturnValue(true);
      const instance = mount(discussion, stream);
      const reply = replyItem();

      jest.spyOn($.fn, 'offset').mockImplementation(function (this: JQuery) {
        return { top: this[0] === reply ? 1000 : 0, left: 0 };
      } as any);
      jest.spyOn($.fn, 'height').mockImplementation(function (this: JQuery) {
        return this[0] === (window as any) ? 800 : 100;
      } as any);
      jest.spyOn((app as any).composer, 'computedHeight').mockReturnValue(300);
      const scrolledTo: number[] = [];
      jest.spyOn($.fn, 'scrollTop').mockImplementation(function (this: JQuery, value?: number) {
        if (value !== undefined) scrolledTo.push(value);
        return this;
      } as any);

      instance.getMarginTop = () => 50;
      instance.settlingTarget = { index: stream.count(), reply: true };
      instance.reScrollToTarget();

      // The placeholder's bottom (1000 + 100) meets the composer's top (800 - 300).
      expect(scrolledTo).toEqual([600]);
    });

    it('finishes a reply jump when there is no item to scroll to', async () => {
      const { discussion, stream } = seed(2);
      jest.spyOn(discussion, 'canReply').mockReturnValue(true);
      const instance = mount(discussion, stream);

      instance.$replyItem = () => $();
      instance.calculatePosition = jest.fn();
      instance.beginSettling = jest.fn();
      instance.loadPostsIfNeeded = jest.fn();
      instance.updateScrubber = jest.fn();
      stream.loadPromise = Promise.resolve();
      stream.paused = true;

      await instance.scrollToItem($(), false, true, true);

      expect(stream.paused).toBe(false);
    });

    it('falls back to the last post rather than an item rendered after it', () => {
      extend(PostStream.prototype, 'endItems', function (items: ItemList<any>) {
        items.remove('reply');
      });
      const originalAfterPost = PostStream.prototype.afterPostItems;
      extend(PostStream.prototype, 'afterPostItems', function (items: ItemList<any>) {
        items.add('advert', m('div', { className: 'TestAfterPost' }));
      });

      try {
        const { discussion, stream } = seed(2);
        jest.spyOn(discussion, 'canReply').mockReturnValue(true);
        const instance = mount(discussion, stream);

        expect(container!.querySelector('.PostStream > :last-child')!.classList.contains('PostStream-afterPost')).toBe(true);
        expect(flashedByReplyJump(instance)).toBe(container!.querySelector('.PostStream-item[data-index="1"]'));
      } finally {
        PostStream.prototype.afterPostItems = originalAfterPost;
      }
    });

    it('jumps to the last post when an extension removes the placeholder', () => {
      extend(PostStream.prototype, 'endItems', function (items: ItemList<any>) {
        items.remove('reply');
        items.add('below', m('div', { className: 'TestNotAnItem', key: 'below' }));
      });
      const { discussion, stream } = seed(2);
      jest.spyOn(discussion, 'canReply').mockReturnValue(true);
      const instance = mount(discussion, stream);

      expect(flashedByReplyJump(instance)).toBe(container!.querySelector('.PostStream-item[data-index="1"]'));
    });
  });

  describe('on a page with tall posts', () => {
    const VIEWPORT_HEIGHT = 500;

    let heroHeight: number;
    let postHeights: number[];
    let placeholderHeight: number;
    let footerHeight: number;

    /**
     * A discussion with one post, and a function that adds the next.
     */
    function seedWithNewPost() {
      const page = seed(2);
      const postIds = page.discussion.postIds();
      page.discussion.postIds = () => postIds.slice(0, 1);
      page.stream.reset(0, 1);

      const addPost = () => {
        page.discussion.postIds = () => postIds;
        page.stream.reset(0, 2);
        m.redraw.sync();
      };

      return { page, addPost };
    }

    /**
     * Stack the hero, the posts, the reply placeholder and a footer, and clamp
     * scrolling to the end of the page and to whole pixels, as browsers do.
     */
    function mountPage({ discussion, stream }: ReturnType<typeof seed>) {
      const onPositionChange = jest.fn();
      jest.spyOn(discussion, 'canReply').mockReturnValue(true);
      const instance = mount(discussion, stream, { onPositionChange });

      const isViewport = (el: any) => [window, document, document.documentElement, document.body].includes(el);
      const topOf = ($item: JQuery) => postHeights.slice(0, Number($item.attr('data-index'))).reduce((sum, height) => sum + height, heroHeight);
      const heightOf = ($item: JQuery) =>
        $item.find('.ReplyPlaceholder').length ? placeholderHeight : postHeights[Number($item.attr('data-index'))];
      const pageHeight = () => {
        const $last = $(container!).find('.PostStream-item').last();

        return topOf($last) + heightOf($last) + footerHeight;
      };

      instance.getMarginTop = () => 0;
      jest.spyOn($.fn, 'offset').mockImplementation(function (this: JQuery) {
        return { top: topOf(this), left: 0 };
      } as any);
      jest.spyOn($.fn, 'outerHeight').mockImplementation(function (this: JQuery) {
        return heightOf(this);
      } as any);
      jest.spyOn($.fn, 'height').mockImplementation(function (this: JQuery) {
        if (!isViewport(this[0])) return heightOf(this);

        return this[0] === (window as any) ? VIEWPORT_HEIGHT : pageHeight();
      } as any);
      jest.spyOn($.fn, 'scrollTop').mockImplementation(function (this: JQuery, value?: number) {
        if (value === undefined) return window.scrollY;
        window.scrollY = Math.floor(Math.min(Math.max(0, value), pageHeight() - VIEWPORT_HEIGHT));

        return this;
      } as any);

      const scrollTo = (top: number) => {
        $(window).scrollTop(top);
        instance.onscroll();
      };

      const goToLast = async () => {
        const top = window.scrollY;
        const jump = stream.goToLast();
        m.redraw.sync();
        await jump;
        await new Promise((resolve) => setTimeout(resolve));
        if (window.scrollY !== top) instance.onscroll();
      };

      scrollTo(0);

      return { instance, scrollTo, goToLast, onPositionChange };
    }

    beforeEach(() => {
      heroHeight = 0;
      postHeights = [2000, 2000, 2000];
      placeholderHeight = 100;
      footerHeight = 300;
    });

    afterEach(() => {
      window.scrollY = 0;
    });

    it.each([1, 3])('leaves the placeholder out of the visible posts, with %i posts', (postCount) => {
      const page = seed(postCount);
      const { stream } = page;
      const { scrollTo } = mountPage(page);

      scrollTo(postCount * 2000 - 400);

      expect(stream.visible).toBeCloseTo(0.2);
      expect(stream.index).toBeCloseTo(postCount + 0.8);
      expect(stream.disabled()).toBe(false);
    });

    it('leaves the placeholder out after a new post has moved it', () => {
      const { page, addPost } = seedWithNewPost();
      const { scrollTo } = mountPage(page);
      scrollTo(1600);

      addPost();
      scrollTo(3600);

      expect(page.stream.visible).toBeCloseTo(0.2);
    });

    it('is past the last post when a long reply preview fills the viewport', () => {
      const page = seed(1);
      const { stream } = page;
      placeholderHeight = 3000;
      const { scrollTo } = mountPage(page);

      scrollTo(3500);

      expect(stream.visible).toBe(0);
      expect(stream.index).toBeCloseTo(2.5);
      expect(stream.disabled()).toBe(false);
    });

    it('is past the last post when something below the placeholder fills the viewport', () => {
      const page = seed(3);
      footerHeight = 1000;
      const { scrollTo } = mountPage(page);

      scrollTo(6200);

      expect(page.stream.visible).toBe(0);
      expect(page.stream.index).toBe(4);
    });

    it('goes to the top of the last post when something below the loaded posts fills the viewport', async () => {
      const page = seed(3);
      page.stream.reset(0, 1);
      footerHeight = 1000;
      const { scrollTo, goToLast } = mountPage(page);
      scrollTo(2200);

      await goToLast();

      expect(page.stream.targetPost).toEqual({ index: 2 });
    });

    it('is at the first post when something above it fills the viewport', () => {
      const page = seed(3);
      heroHeight = 800;
      mountPage(page);

      expect(page.stream.visible).toBe(0);
      expect(page.stream.index).toBe(1);
    });

    it('follows the placeholder when jumping to it again after a new post', () => {
      const { page, addPost } = seedWithNewPost();
      const { instance } = mountPage(page);
      instance.scrollToIndex(0, false, true);
      expect(page.stream.index).toBe(2);

      addPost();
      instance.scrollToIndex(1, false, true);

      expect(page.stream.index).toBe(3);
    });

    it('leaves the position alone when scrolling to an item that has none', () => {
      const page = seed(3);
      const { instance } = mountPage(page);
      const { index } = page.stream;

      instance.scrollToItem($('<div class="PostStream-item"></div>'), false, false);

      expect(page.stream.index).toBe(index);
    });

    it('goes to the top of a tall last post, then to its end, and stays there', async () => {
      const { goToLast } = mountPage(seed(3));

      await goToLast();
      expect(window.scrollY).toBe(4000);

      await goToLast();
      expect(window.scrollY).toBe(5500);

      await goToLast();
      expect(window.scrollY).toBe(5500);
    });

    it('goes to the end of the only post, and names it as read', async () => {
      const page = seed(1);
      const { goToLast, onPositionChange } = mountPage(page);

      await goToLast();

      expect(window.scrollY).toBe(1500);
      expect(page.stream.index).toBeCloseTo(1.75);
      expect(onPositionChange).toHaveBeenLastCalledWith(1, 1, 1);
    });

    it('goes to the end of the post above an open composer', async () => {
      const { goToLast } = mountPage(seed(1));
      jest.spyOn(app.composer, 'isVisible').mockReturnValue(true);
      jest.spyOn(app.composer, 'computedHeight').mockReturnValue(200);

      await goToLast();

      expect(window.scrollY).toBe(1700);
    });

    it('goes to the end of the post above a minimized composer', async () => {
      const { goToLast } = mountPage(seed(1));
      const composer = $('<div class="Composer"></div>').appendTo(container!);
      const outerHeight = $.fn.outerHeight as jest.Mock<any>;
      const original = outerHeight.getMockImplementation()!;
      outerHeight.mockImplementation(function (this: JQuery) {
        return this[0] === composer[0] ? 46 : original.call(this);
      });
      jest.spyOn(app.composer, 'isVisible').mockReturnValue(true);
      jest.spyOn(app.composer, 'computedHeight').mockReturnValue('');

      await goToLast();

      expect(window.scrollY).toBe(1546);
    });

    it('goes to the end when the browser has rounded the scroll position to just above the last post', async () => {
      postHeights = [2000, 2000.4, 2000];
      const { scrollTo, goToLast, onPositionChange } = mountPage(seed(3));
      scrollTo(4000);

      await goToLast();

      expect(window.scrollY).toBe(5500);
      expect(onPositionChange).toHaveBeenLastCalledWith(3, 3, 3);
    });

    it('does not scroll back up when the reader is past the last post', async () => {
      const { scrollTo, goToLast } = mountPage(seed(2));
      scrollTo(3800);

      await goToLast();

      expect(window.scrollY).toBe(3800);
    });

    it('stays at, and keeps naming, a last post too short to reach the top', async () => {
      const page = seed(3);
      postHeights = [2000, 150, 50];
      placeholderHeight = 50;
      const { scrollTo, goToLast, onPositionChange } = mountPage(page);
      scrollTo(2050);

      await goToLast();
      await goToLast();

      expect(window.scrollY).toBe(2050);
      expect(page.stream.index).toBe(3);
      expect(onPositionChange).toHaveBeenLastCalledWith(3, 3, 3);
    });

    it('keeps the end in view while the last post is still growing', async () => {
      postHeights = [2000];
      const { instance, goToLast } = mountPage(seed(1));
      await goToLast();

      postHeights = [2600];
      instance.reScrollToTarget();

      expect(window.scrollY).toBe(2100);
    });
  });

  function render(discussion: Discussion, stream: PostStreamState) {
    return mq(PostStream, { discussion, stream });
  }
});

describe('PostStream look-ahead loading', () => {
  const viewport = 800;
  let nextId = 2000;

  function setUp(postHeight: number, [start, end]: [number, number]) {
    const base = nextId;
    nextId += 121;
    const postIds = Array.from({ length: 120 }, (_, i) => String(base + i));
    app.store.pushPayload({
      data: {
        id: String(base),
        type: 'discussions',
        attributes: { title: 'Discussion title' },
        relationships: { posts: { data: postIds.map((id) => ({ id, type: 'posts' })) } },
      },
    });

    const stream = new PostStreamState(app.store.getById<Discussion>('discussions', String(base))!, []);
    stream.reset(start, end);
    stream.loadPage = jest.fn();
    stream.loadNext = jest.fn(() => stream._loadNext());
    stream.loadPrevious = jest.fn(() => stream._loadPrevious());

    const instance = new (PostStream as any)();
    instance.stream = stream;
    instance.getMarginTop = () => 0;
    instance.element = document.createElement('div');
    for (let index = 0; index < 120; index++) {
      instance.element.insertAdjacentHTML('beforeend', `<div class="PostStream-item" data-index="${index}"></div>`);
    }

    jest.spyOn($.fn, 'height').mockImplementation(function (this: JQuery) {
      return this[0] === (window as any) ? viewport : 0;
    } as any);
    jest.spyOn($.fn, 'offset').mockImplementation(function (this: JQuery) {
      return { top: Number((this[0] as HTMLElement).dataset.index) * postHeight, left: 0 };
    } as any);
    jest.spyOn($.fn, 'outerHeight').mockReturnValue(postHeight as any);

    return { instance, stream };
  }

  function check({ postHeight, window, top, direction }: { postHeight: number; window: [number, number]; top: number; direction: number }) {
    const { instance, stream } = setUp(postHeight, window);
    instance.loadPostsIfNeeded(top, direction);

    return stream;
  }

  afterEach(() => jest.restoreAllMocks());

  it('requests the next page while the end of the stream is still several viewports below', () => {
    // The end of the stream (60,000) is 2,000 px below the viewport.
    const stream = check({ postHeight: 1000, window: [0, 60], top: 57200, direction: 1 });

    expect(stream.loadNext).toHaveBeenCalled();
  });

  it('requests the previous page while the start of the stream is still several viewports above', () => {
    const stream = check({ postHeight: 1000, window: [40, 100], top: 42000, direction: -1 });

    expect(stream.loadPrevious).toHaveBeenCalled();
  });

  it('only looks ahead in the direction the reader scrolls', () => {
    expect(check({ postHeight: 1000, window: [0, 60], top: 57200, direction: -1 }).loadNext).not.toHaveBeenCalled();
    expect(check({ postHeight: 1000, window: [40, 100], top: 42000, direction: 1 }).loadPrevious).not.toHaveBeenCalled();
    expect(check({ postHeight: 1000, window: [0, 60], top: 57200, direction: 0 }).loadNext).not.toHaveBeenCalled();
  });

  it('does not request pages that are further away than the look-ahead', () => {
    const stream = check({ postHeight: 1000, window: [40, 100], top: 70000, direction: 1 });

    expect(stream.loadNext).not.toHaveBeenCalled();
    expect(stream.loadPrevious).not.toHaveBeenCalled();
  });

  it('does not load the next page early when that would unload posts on screen', () => {
    // Loading the next page unloads posts 0-40; the viewport shows 32-39.
    const stream = check({ postHeight: 100, window: [0, 60], top: 3200, direction: 1 });

    expect(stream.loadNext).not.toHaveBeenCalled();
  });

  it('does not load the previous page early when that would unload posts on screen', () => {
    // Loading the previous page unloads posts 60-99; the viewport shows 54-61.
    const stream = check({ postHeight: 100, window: [40, 100], top: 5400, direction: -1 });

    expect(stream.loadPrevious).not.toHaveBeenCalled();
  });

  it('loads the next page early when what it unloads is well off screen', () => {
    // Loading the next page unloads posts 41-80, which end 1,000 px above the viewport.
    const stream = check({ postHeight: 200, window: [41, 100], top: 17200, direction: 1 });

    expect(stream.loadNext).toHaveBeenCalled();
  });

  it('still loads the next page once its end is about to come into view', () => {
    const stream = check({ postHeight: 100, window: [0, 60], top: 5000, direction: 0 });

    expect(stream.loadNext).toHaveBeenCalled();
  });

  it('does not load back the page it has just unloaded while the reader scrolls up', () => {
    const { instance, stream } = setUp(100, [40, 100]);

    // Within 300 px of the start: the previous page loads and 60-99 unload.
    instance.loadPostsIfNeeded(4100, -1);
    expect(stream.visibleEnd).toBe(60);

    instance.loadPostsIfNeeded(4050, -1);

    expect(stream.loadNext).not.toHaveBeenCalled();
  });
});

describe('PostStream placeholder height', () => {
  let nextId = 900;
  let container: HTMLElement;
  const heights: Record<string, number> = {};
  const originalOffsetHeight = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'offsetHeight')!;

  function seed(postCount: number, loadedOffsets: number[]) {
    const base = nextId;
    nextId += postCount + 1;

    const discussionId = String(base);
    const postIds = Array.from({ length: postCount }, (_, i) => String(base + 1 + i));

    app.store.pushPayload({
      data: {
        id: discussionId,
        type: 'discussions',
        attributes: { title: 'Discussion title' },
        relationships: { posts: { data: postIds.map((id) => ({ id, type: 'posts' })) } },
      },
    });

    const load = (offsets: number[]) =>
      app.store.pushPayload({
        data: offsets.map((offset) => ({
          id: postIds[offset],
          type: 'posts',
          attributes: { number: offset + 1, contentType: 'comment', canEdit: true, createdAt: new Date(), contentHtml: `<p>Post</p>` },
          relationships: { discussion: { data: { id: discussionId, type: 'discussions' } } },
        })),
      });

    load(loadedOffsets);

    const discussion = app.store.getById<Discussion>('discussions', discussionId)!;
    const stream = new PostStreamState(discussion, []);
    stream.reset(0, loadedOffsets.length);

    return { discussion, stream, load };
  }

  function mount(discussion: Discussion, stream: PostStreamState) {
    container = document.createElement('div');
    document.body.appendChild(container);
    m.mount(container, { view: () => m(PostStream, { discussion, stream }) });
  }

  function minHeightOf(index: number): string {
    return (container.querySelector(`.PostStream-item[data-index="${index}"] > .Post`) as HTMLElement).style.minHeight;
  }

  beforeEach(() => {
    if (!app.session) app.boot();

    Object.defineProperty(HTMLElement.prototype, 'offsetHeight', {
      configurable: true,
      get(this: HTMLElement) {
        return this.classList.contains('Post') ? heights[this.parentElement?.dataset.number ?? ''] ?? 0 : 0;
      },
    });
  });

  afterEach(() => {
    Object.defineProperty(HTMLElement.prototype, 'offsetHeight', originalOffsetHeight);
    m.mount(container, null);
    container.remove();
    for (const key of Object.keys(heights)) delete heights[key];
  });

  it('sizes placeholders like the posts already loaded', () => {
    const { discussion, stream } = seed(4, [0, 1]);
    heights['1'] = 300;
    heights['2'] = 500;
    mount(discussion, stream);

    stream.visibleEnd = 4;
    m.redraw.sync();

    expect(minHeightOf(2)).toBe('400px');
    expect(minHeightOf(3)).toBe('400px');
  });

  it('keeps a placeholder at the height it was given while the loaded posts change', () => {
    const { discussion, stream } = seed(4, [0, 1]);
    heights['1'] = 300;
    heights['2'] = 500;
    mount(discussion, stream);
    stream.visibleEnd = 4;
    m.redraw.sync();

    heights['1'] = 900;
    m.redraw.sync();

    expect(minHeightOf(2)).toBe('400px');
  });

  it('drops the height once the post has loaded', () => {
    const { discussion, stream, load } = seed(4, [0, 1]);
    heights['1'] = 300;
    heights['2'] = 500;
    mount(discussion, stream);
    stream.visibleEnd = 4;
    m.redraw.sync();

    load([2]);
    m.redraw.sync();

    expect(minHeightOf(2)).toBe('');
    expect(minHeightOf(3)).toBe('400px');
  });

  it('sizes placeholders by the typical post rather than one very tall one', () => {
    const { discussion, stream } = seed(5, [0, 1, 2]);
    heights['1'] = 100;
    heights['2'] = 120;
    heights['3'] = 15000;
    mount(discussion, stream);

    stream.visibleEnd = 5;
    m.redraw.sync();

    expect(minHeightOf(3)).toBe('120px');
  });

  it('leaves placeholders at their own height when no post has loaded to measure', () => {
    const { discussion, stream } = seed(2, []);
    stream.reset(0, 2);
    mount(discussion, stream);
    m.redraw.sync();

    expect(minHeightOf(0)).toBe('');
  });
});
