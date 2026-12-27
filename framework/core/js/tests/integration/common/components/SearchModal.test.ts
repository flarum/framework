import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { jest } from '@jest/globals';
import SearchModal from '../../../../src/common/components/SearchModal';
import GeneralSearchSource from '../../../../src/admin/components/GeneralSearchSource';
import SearchState from '../../../../src/common/states/SearchState';
import { app } from '../../../../src/admin';
import Stream from '../../../../src/common/utils/Stream';
import RequestError from '../../../../src/common/utils/RequestError';
import m from 'mithril';

beforeAll(() => bootstrapAdmin());

describe('SearchModal.selectResult', () => {
  beforeAll(() => app.boot());
  afterEach(() => jest.restoreAllMocks());

  /**
   * Creates a minimal SearchModal instance with mocked internals
   * so that selectResult() can be tested without a full DOM mount.
   */
  function makeModal(
    itemHtml: string,
    query: string = 'test'
  ): SearchModal & { routeSetSpy: jest.Mock; buttonClickSpy: jest.Mock; linkClickSpy: jest.Mock; closeSpy: jest.Mock } {
    const modal = new SearchModal();

    // Set up required Stream properties
    (modal as any).query = Stream(query);
    (modal as any).loadingSources = [];
    (modal as any).searchTimeout = undefined;
    (modal as any).index = 0;
    (modal as any).activeSource = Stream(new GeneralSearchSource());
    (modal as any).searchState = new SearchState();
    (modal as any).sources = [new GeneralSearchSource()];

    // Build the real jsdom <li> element for getItem() to return
    const ul = document.createElement('ul');
    ul.innerHTML = itemHtml;
    const li = ul.firstElementChild!;

    // Spy on m.route.set
    const routeSetSpy = jest.fn();
    (m as any).route = { set: routeSetSpy };

    // Track button clicks
    const buttonClickSpy = jest.fn();
    const button = li.querySelector('button');
    if (button) {
      button.addEventListener('click', buttonClickSpy);
    }

    // Track clicks on the result's link, without letting jsdom follow it
    const linkClickSpy = jest.fn((e: Event) => e.preventDefault());
    li.querySelector('a')?.addEventListener('click', linkClickSpy);

    const closeSpy = jest.spyOn(app.modal, 'close').mockImplementation(() => {});

    // Mock getItem() to return a jQuery wrapper of the li
    (modal as any).getItem = () => $(li);

    return Object.assign(modal, { routeSetSpy, buttonClickSpy, linkClickSpy, closeSpy });
  }

  it('navigates via m.route.set when item has data-id and gotoItem returns a URL', () => {
    const modal = makeModal('<li data-id="ext-id"><a href="/admin/extensions/flarum-foo">Flarum Foo</a></li>');

    // Override gotoItem to return a URL (as forum sources do)
    (modal as any).activeSource().gotoItem = () => '/admin/extensions/flarum-foo';

    modal.selectResult();

    expect(modal.routeSetSpy).toHaveBeenCalledWith('/admin/extensions/flarum-foo');
  });

  // Navigating to the page that is already open doesn't start a new page,
  // which is otherwise what closes the modal (#5125).
  it('closes once it has navigated to the chosen result', () => {
    const modal = makeModal('<li data-id="ext-id"><a href="/u/admin">admin</a></li>');

    (modal as any).activeSource().gotoItem = () => '/u/admin';

    modal.selectResult();

    expect(modal.routeSetSpy).toHaveBeenCalledWith('/u/admin');
    expect(modal.closeSpy).toHaveBeenCalledTimes(1);
  });

  // GeneralSearchSource sets data-id but gotoItem() returns null, so the result's
  // link is followed. Under the admin's hash routing that link's href is
  // `#/extension/…`, and passing it to m.route.set added a second `#` (#5124).
  it('follows the link itself when gotoItem returns null (admin GeneralSearchSource)', () => {
    const modal = makeModal('<li data-id="flarum-tags-tag-name"><a href="#/extension/flarum-tags">Tags</a></li>');

    (modal as any).activeSource().gotoItem = () => null;

    modal.selectResult();

    expect(modal.linkClickSpy).toHaveBeenCalledTimes(1);
    expect(modal.routeSetSpy).not.toHaveBeenCalled();
  });

  it('follows the link itself when the item has no data-id', () => {
    const modal = makeModal('<li><a href="#/basics">Basics</a></li>');

    modal.selectResult();

    expect(modal.linkClickSpy).toHaveBeenCalledTimes(1);
    expect(modal.routeSetSpy).not.toHaveBeenCalled();
  });

  it('clicks a button when item has no link and no data-id', () => {
    const modal = makeModal('<li><button type="button">Go</button></li>', 'test');

    // No link in item, ensure no navigation
    modal.selectResult();

    expect(modal.routeSetSpy).not.toHaveBeenCalled();
    expect(modal.buttonClickSpy).toHaveBeenCalled();
  });

  it('does not throw when item has neither a link nor a button', () => {
    // Previously this would crash: item.find('button')[0].click() when no button exists
    const modal = makeModal('<li><span>No interactive element</span></li>');

    expect(() => modal.selectResult()).not.toThrow();
    expect(modal.routeSetSpy).not.toHaveBeenCalled();
  });
});

describe('SearchModal.setIndex', () => {
  function makeModal(items: string) {
    const modal = new SearchModal();
    modal.element = document.createElement('div');
    modal.element.innerHTML = `<ul class="Dropdown-menu">${items}</ul>`;

    return modal;
  }

  it.each([-1, 1])('does not throw when moving to %d without any results', (index) => {
    const modal = makeModal('<li class="Dropdown-message">No results</li>');

    expect(() => modal.setIndex(index, true)).not.toThrow();
  });

  it.each([-1, 1])('still starts at the first result after moving to %d without any', (index) => {
    const modal = makeModal('');

    modal.setIndex(index, true);
    modal.element.querySelector('ul')!.innerHTML = '<li>One</li><li>Two</li>';
    modal.setIndex(modal.getCurrentNumericIndex());

    expect(modal.element.querySelector('.active')!.textContent).toBe('One');
  });

  it('highlights the result it moves to', () => {
    const modal = makeModal('<li>One</li><li>Two</li>');

    modal.setIndex(1, true);

    expect(modal.element.querySelector('.active')!.textContent).toBe('Two');
  });
});

describe('SearchModal result links', () => {
  beforeAll(() => app.boot());
  afterEach(() => jest.restoreAllMocks());

  /**
   * A results list with one link, its clicks handed to the modal the way the
   * rendered list hands them over.
   */
  function results(linkAttrs: string = '') {
    const modal = new SearchModal();
    const closeSpy = jest.spyOn(app.modal, 'close').mockImplementation(() => {});

    const ul = document.createElement('ul');
    ul.innerHTML = `<li><a href="/u/admin" ${linkAttrs}>admin</a><button type="button">More</button></li>`;
    ul.addEventListener('click', (e) => (modal as any).onLinkClick(e));

    const link = ul.querySelector('a')!;
    link.addEventListener('click', (e) => e.preventDefault());

    return { modal, closeSpy, link, button: ul.querySelector('button')! };
  }

  it("closes once a result's link is clicked, even when it leads to the page already open", () => {
    const { closeSpy, link } = results();

    link.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, button: 0 }));

    expect(closeSpy).toHaveBeenCalledTimes(1);
  });

  it('stays open for a click meant for a new tab or window', () => {
    const { closeSpy, link } = results();

    for (const modifier of ['ctrlKey', 'metaKey', 'shiftKey']) {
      link.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, button: 0, [modifier]: true }));
    }

    expect(closeSpy).not.toHaveBeenCalled();
  });

  it('stays open for a link that opens in a new tab', () => {
    const { closeSpy, link } = results('target="_blank"');

    link.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, button: 0 }));

    expect(closeSpy).not.toHaveBeenCalled();
  });

  it('ignores clicks that are not on a link', () => {
    const { closeSpy, button } = results();

    button.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, button: 0 }));

    expect(closeSpy).not.toHaveBeenCalled();
  });
});

describe('SearchModal Escape key', () => {
  beforeAll(() => app.boot());
  afterEach(() => {
    jest.restoreAllMocks();
    document.body.innerHTML = '';
  });

  // Rendered into the document, as mithril-query's own elements don't take a KeyboardEvent.
  function pressEscape(query: string) {
    const searchState = new SearchState();
    searchState.setValue(query);

    const attrs = { searchState, sources: [new GeneralSearchSource()], state: app.modal, animateShow: () => {} };
    const root = document.body.appendChild(document.createElement('div'));
    const render = () => m.render(root, m(SearchModal as any, attrs));
    render();

    const input = root.querySelector<HTMLInputElement>('.SearchModal-input')!;
    const redrawSpy = jest.spyOn(m, 'redraw').mockImplementation(() => {});
    const event = new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, which: 27, bubbles: true, cancelable: true });

    input.dispatchEvent(event);

    return { input, render, event, redrawSpy };
  }

  it('is left for the modal manager when there is no text', () => {
    const { event } = pressEscape('');

    expect(event.defaultPrevented).toBe(false);
  });

  it('clears the text and redraws the input', () => {
    const { input, render, event, redrawSpy } = pressEscape('hello');

    expect(event.defaultPrevented).toBe(true);
    expect(redrawSpy).toHaveBeenCalled();

    render();
    expect(input.value).toBe('');
  });

  it('is not left for the modal manager while it is held down after clearing the text', () => {
    const { input } = pressEscape('hello');
    const event = new KeyboardEvent('keydown', { key: 'Escape', keyCode: 27, which: 27, bubbles: true, cancelable: true, repeat: true });

    input.dispatchEvent(event);

    expect(event.defaultPrevented).toBe(true);
  });
});

describe('SearchModal.activeTabItems', () => {
  beforeAll(() => app.boot());

  it('includes fullPageLink immediately while results are loading', () => {
    const modal = new SearchModal();
    (modal as any).query = Stream('test');
    (modal as any).loadingSources = ['discussions'];
    const fakeSource = {
      resource: 'discussions',
      isCached: () => false,
      fullPage: () => m('li', 'Search all discussions for "test"'),
      view: () => [],
      customGrouping: () => false,
    };
    (modal as any).activeSource = Stream(fakeSource);
    (modal as any).gambits = () => [];

    const items = modal.activeTabItems();

    expect(JSON.stringify(items.get('results'))).not.toContain('It looks like there are no results here.');
    expect(items.has('fullPageLink')).toBe(true);
    expect(items.getPriority('fullPageLink')).toBe(80);
  });

  it('retains fullPageLink at the same priority once results have loaded', () => {
    const modal = new SearchModal();
    (modal as any).query = Stream('test');
    (modal as any).loadingSources = [];
    const fakeSource = {
      resource: 'discussions',
      fullPage: () => m('li', 'Search all discussions for "test"'),
      view: () => [m('li', 'Result 1')],
      customGrouping: () => false,
    };
    (modal as any).activeSource = Stream(fakeSource);
    (modal as any).gambits = () => [];

    const items = modal.activeTabItems();

    expect(items.has('fullPageLink')).toBe(true);
    expect(items.getPriority('fullPageLink')).toBe(80);
  });

  it('does not include fullPageLink when query is empty', () => {
    const modal = new SearchModal();
    (modal as any).query = Stream('');
    (modal as any).loadingSources = [];
    const fakeSource = {
      resource: 'discussions',
      fullPage: () => m('li', 'Search all discussions for ""'),
      view: () => [],
      customGrouping: () => false,
    };
    (modal as any).activeSource = Stream(fakeSource);
    (modal as any).gambits = () => [];

    const items = modal.activeTabItems();

    expect(items.has('fullPageLink')).toBe(false);
  });
});

describe('SearchModal.search', () => {
  beforeAll(() => app.boot());
  beforeEach(() => jest.useFakeTimers());
  afterEach(() => {
    jest.useRealTimers();
    jest.restoreAllMocks();
  });

  /** Like core's sources, it counts a query as cached from the moment it is requested. */
  function makeSource() {
    const results = new Map<string, any[]>();
    const request = jest.fn<(query: string) => Promise<any[]>>();

    return {
      resource: 'discussions',
      request,
      isCached: (query: string) => results.has(query),
      search: async (query: string) => {
        results.set(query, []);
        results.set(query, await request(query));
      },
      view: (query: string) => results.get(query) ?? [],
      fullPage: () => null,
      customGrouping: () => false,
    };
  }

  function makeModal(source: ReturnType<typeof makeSource>) {
    const modal = new SearchModal() as any;
    modal.query = Stream('');
    modal.activeSource = Stream(source);
    modal.searchState = new SearchState();
    modal.sources = [source];
    modal.gambits = () => [];

    return modal;
  }

  async function searchFor(modal: any, query: string) {
    modal.query(query);
    modal.search(query);
    await jest.advanceTimersByTimeAsync(1000);
  }

  const requestError = () => new RequestError(500, '', { url: '/api/discussions' } as any, {} as any);

  const FAILED = 'Something went wrong with this search.';
  const NO_RESULTS = 'It looks like there are no results here.';

  const messages = (modal: any): string => JSON.stringify(modal.activeTabItems().get('results'));

  it('stops loading when the request fails, without calling it an empty result', async () => {
    const source = makeSource();
    const modal = makeModal(source);
    source.request.mockRejectedValue(requestError());

    await searchFor(modal, 'hello');

    expect(modal.loadingSources).toEqual([]);
    expect(messages(modal)).toContain(FAILED);
    expect(messages(modal)).not.toContain(NO_RESULTS);
  });

  it('requests a failed query again the next time it is searched', async () => {
    const source = makeSource();
    const modal = makeModal(source);
    source.request.mockRejectedValueOnce(requestError()).mockResolvedValue([]);

    await searchFor(modal, 'hello');
    await searchFor(modal, 'hello world');
    await searchFor(modal, 'hello');

    expect(source.request.mock.calls.map(([query]) => query)).toEqual(['hello', 'hello world', 'hello']);
    expect(messages(modal)).toContain(NO_RESULTS);
    expect(messages(modal)).not.toContain(FAILED);

    await searchFor(modal, 'hello');

    expect(source.request).toHaveBeenCalledTimes(3);
  });

  it('does not send a retry twice while it is still loading', async () => {
    const source = makeSource();
    const modal = makeModal(source);
    source.request.mockRejectedValueOnce(requestError()).mockReturnValue(new Promise(() => {}));

    await searchFor(modal, 'hello');
    await searchFor(modal, 'hello');
    await searchFor(modal, 'hello');

    expect(source.request).toHaveBeenCalledTimes(2);
    expect(modal.loadingSources).toEqual(['discussions']);
  });

  it('only marks the query that failed', async () => {
    const source = makeSource();
    const modal = makeModal(source);
    source.request.mockRejectedValueOnce(requestError()).mockResolvedValue([]);

    await searchFor(modal, 'hello');
    await searchFor(modal, 'hello world');

    expect(messages(modal)).toContain(NO_RESULTS);
  });

  it('keeps a newer search loading when an older one fails', async () => {
    const source = makeSource();
    const modal = makeModal(source);
    let failOlder!: (error: unknown) => void;
    source.request.mockReturnValueOnce(new Promise((_, reject) => (failOlder = reject))).mockReturnValue(new Promise(() => {}));

    await searchFor(modal, 'hel');
    await searchFor(modal, 'hello');
    failOlder(requestError());
    await jest.advanceTimersByTimeAsync(0);

    expect(modal.loadingSources).toEqual(['discussions']);
    expect(messages(modal)).not.toContain(NO_RESULTS);
    expect(messages(modal)).not.toContain(FAILED);
  });

  it('keeps loading while more is typed during a request', async () => {
    const source = makeSource();
    const modal = makeModal(source);
    source.request.mockReturnValue(new Promise(() => {}));

    await searchFor(modal, 'hel');
    modal.query('hello');
    modal.search('hello');

    expect(messages(modal)).not.toContain(NO_RESULTS);
    expect(modal.isLoadingResults()).toBe(true);
  });

  it('stops loading when a newer search fails while an older one is still loading', async () => {
    const source = makeSource();
    source.isCached = () => false;
    const modal = makeModal(source);
    source.request.mockReturnValueOnce(new Promise(() => {})).mockRejectedValue(requestError());

    await searchFor(modal, 'hel');
    await searchFor(modal, 'hello');

    expect(messages(modal)).toContain(FAILED);
    expect(modal.isLoadingResults()).toBe(false);
  });

  it('shows the results of a newer search while an older one is still loading', async () => {
    const source = makeSource();
    const modal = makeModal(source);
    source.request.mockReturnValueOnce(new Promise(() => {})).mockResolvedValue([]);

    await searchFor(modal, 'hel');
    await searchFor(modal, 'hello');

    expect(messages(modal)).toContain(NO_RESULTS);
  });

  it('requests a query once at a time from a source that only caches its results', async () => {
    const source = makeSource();
    source.isCached = () => false;
    const modal = makeModal(source);
    source.request.mockReturnValue(new Promise(() => {}));

    await searchFor(modal, 'hello');
    await searchFor(modal, 'hello');

    expect(source.request).toHaveBeenCalledTimes(1);
  });

  it('says the search failed next to results that did not need the request', async () => {
    const source = makeSource();
    source.view = () => [m('li', 'Known user')];
    const modal = makeModal(source);
    source.request.mockRejectedValue(requestError());

    await searchFor(modal, 'hello');

    expect(messages(modal)).toContain('Known user');
    expect(messages(modal)).toContain(FAILED);
  });

  it('settles for a failed request, which has already shown its error', async () => {
    const source = makeSource();
    source.request.mockRejectedValue(requestError());

    await expect(makeModal(source).loadResults(source, 'hello')).resolves.toBeUndefined();
  });

  it('still reports an error that is not a failed request', async () => {
    const source = makeSource();
    const modal = makeModal(source);
    const error = new TypeError('Broken source');
    source.request.mockRejectedValue(error);

    await expect(modal.loadResults(source, 'hello')).rejects.toBe(error);
    expect(modal.loadingSources).toEqual([]);
  });
});
