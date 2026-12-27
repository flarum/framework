import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';
import { jest } from '@jest/globals';

import SearchManager from 'flarum/common/SearchManager';
import PageState from 'flarum/common/states/PageState';
import IndexPage from 'flarum/forum/components/IndexPage';
import DiscussionListState from 'flarum/forum/states/DiscussionListState';
import GlobalSearchState from 'flarum/forum/states/GlobalSearchState';

import addTagFilter from '../../../src/forum/addTagFilter';
import Tag from '../../../src/common/models/Tag';

const coreJsDir = resolve(dirname(fileURLToPath(import.meta.url)), '../../../../../../framework/core/js');

/**
 * The slug the current route would expose via m.route.param('tags'), as
 * surfaced through app.search.state.params(). Tests drive navigation by
 * changing this value — app.currentTag() must stay consistent with it.
 */
let routeTagsParam: string | undefined;

/** What m.route.param() would return for the current route. */
let routeParams: Record<string, unknown> = {};

beforeAll(() => {
  const cwd = process.cwd();

  try {
    process.chdir(coreJsDir);
    bootstrapForum();
  } finally {
    process.chdir(cwd);
  }

  app.boot();

  (app.store.models as any).tags = Tag;

  app.store.pushPayload({
    data: [
      {
        id: '1',
        type: 'tags',
        attributes: { slug: 'general', name: 'General' },
        relationships: { children: { data: [] } },
      },
      {
        id: '2',
        type: 'tags',
        attributes: { slug: 'bugs', name: 'Bugs' },
        relationships: { children: { data: [] } },
      },
      {
        id: '3',
        type: 'tags',
        attributes: { slug: 'sorted', name: 'Sorted', defaultSort: 'az' },
        relationships: { children: { data: [] } },
      },
      {
        id: '4',
        type: 'tags',
        attributes: { slug: 'stale', name: 'Stale', defaultSort: 'sort_from_a_removed_extension' },
        relationships: { children: { data: [] } },
      },
    ],
  });

  addTagFilter();

  (app as any).search = { state: { params: () => ({ tags: routeTagsParam }) } };
});

beforeEach(() => {
  routeTagsParam = undefined;
  routeParams = {};
  (app as any).currentActiveTag = undefined;
  (app as any).currentTagLoading = false;
});

describe('app.currentTag()', () => {
  it('resolves the tag for the current route and caches it', () => {
    routeTagsParam = 'general';

    const tag = app.currentTag();

    expect(tag).toBeDefined();
    expect(tag!.slug()).toBe('general');
    expect((app as any).currentActiveTag).toBe(tag);
  });

  it('returns the cached tag for the same slug without refetching', () => {
    routeTagsParam = 'general';

    const first = app.currentTag();

    const find = jest.spyOn(app.store, 'find');
    const second = app.currentTag();
    find.mockRestore();

    expect(second).toBe(first);
    expect(find).not.toHaveBeenCalled();
  });

  it('matches the cached tag against the slug case-insensitively', () => {
    routeTagsParam = 'general';
    const first = app.currentTag();

    routeTagsParam = 'General';

    expect(app.currentTag()).toBe(first);
  });

  it('returns undefined on a route with no tags param, even when a tag was cached', () => {
    // Visit a tag page…
    routeTagsParam = 'general';
    expect(app.currentTag()).toBeDefined();

    // …then navigate to a route with no tags param (e.g. a custom homepage).
    // The cached tag no longer matches the route and must not leak into it:
    // consumers such as the composer's tag preselection and the sidebar's
    // "Start a Discussion" gating read this on every route.
    routeTagsParam = undefined;

    expect(app.currentTag()).toBeUndefined();
    expect((app as any).currentActiveTag).toBeUndefined();
  });

  it('re-resolves when the route points at a different tag than the cached one', () => {
    routeTagsParam = 'general';
    expect(app.currentTag()!.slug()).toBe('general');

    routeTagsParam = 'bugs';

    expect(app.currentTag()!.slug()).toBe('bugs');
  });
});

describe('when the current tag has to be requested', () => {
  const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
  let current: PageState;

  beforeEach(() => {
    current = app.current;
    app.current = new PageState(null);
  });

  afterEach(() => {
    app.current = current;
    jest.restoreAllMocks();
  });

  // A failed request redraws the page, and the page asks for its tag on every redraw.
  it.each([
    ['fails', () => Promise.reject(new Error('not found'))],
    ['answers with a tag under another slug', () => Promise.resolve()],
  ])('asks once per visit if the request %s', async (_name, response) => {
    const find = jest.spyOn(app.store, 'find').mockImplementation(response as any);
    routeTagsParam = 'missing';

    for (let i = 0; i < 3; i++) {
      expect(app.currentTag(true)).toBeUndefined();
      await settle();
    }

    expect(find).toHaveBeenCalledTimes(1);

    app.current = new PageState(null);
    app.currentTag(true);

    expect(find).toHaveBeenCalledTimes(2);
    await settle();
  });

  it.each([
    ['c#', 'c%23'],
    ['why?', 'why%3F'],
    ['100%', '100%25'],
  ])('asks for %s by its encoded slug', async (slug, id) => {
    const find = jest.spyOn(app.store, 'find').mockResolvedValue(undefined as any);
    routeTagsParam = slug;

    app.currentTag(true);
    await settle();

    expect(find).toHaveBeenCalledWith('tags', id, expect.anything());
  });

  // The composer preselects the parent with the child, and the API requires it.
  it('requests a known child tag that came without its parent', async () => {
    const child = { id: '20', type: 'tags', attributes: { slug: 'orphan', name: 'Orphan', isChild: true } };
    app.store.pushPayload({ data: [child] } as any);
    const find = jest.spyOn(app.store, 'find').mockImplementation((async () => {
      app.store.pushPayload({ data: [{ ...child, relationships: { parent: { data: { type: 'tags', id: '1' } } } }] } as any);
    }) as any);
    routeTagsParam = 'orphan';

    app.currentTag(true);
    await settle();

    expect((app.currentTag(true)!.parent() as Tag).slug()).toBe('general');
    expect(find).toHaveBeenCalledTimes(1);
  });

  it('still shows a known tag whose children could not be loaded', async () => {
    app.store.pushPayload({ data: [{ id: '5', type: 'tags', attributes: { slug: 'childless', name: 'Childless' } }] } as any);
    const find = jest.spyOn(app.store, 'find').mockRejectedValue(new Error('unavailable'));
    routeTagsParam = 'childless';

    app.currentTag(true);
    await settle();

    expect(app.currentTag(true)?.slug()).toBe('childless');
    expect(find).toHaveBeenCalledTimes(1);
  });
});

/**
 * A tag can name the order its page opens with.
 *
 * The server applies it when rendering the page, but the first client-side
 * request is built from the URL alone — so without this the list is fetched
 * again in the default order and replaces the one the reader arrived to.
 */
describe("a tag's default sort", () => {
  // Drive the real state object, so what is asserted is what the forum does.
  const params = () => new GlobalSearchState().params();

  beforeEach(() => {
    (m as any).route = { param: (key: string) => routeParams[key] };
  });

  it('is used when the reader has not asked for a sort', () => {
    routeParams = { tags: 'sorted' };

    expect(params().sort).toBe('az');
  });

  it('leaves a sort chosen by the reader alone', () => {
    routeParams = { tags: 'sorted', sort: 'newest' };

    expect(params().sort).toBe('newest');
  });

  it('is used when the sort in the address is not a string', () => {
    routeParams = { tags: 'sorted', sort: ['newest'] };

    expect(params().sort).toBe('az');
  });

  it('is used when the sort in the address is empty', () => {
    routeParams = { tags: 'sorted', sort: '' };

    expect(params().sort).toBe('az');
  });

  it('leaves a sort of "true" in the address alone', () => {
    // Mithril reads `?sort=true` as a boolean.
    routeParams = { tags: 'sorted', sort: true };

    expect(params().sort).toBe('true');
  });

  it('is absent for a tag that has not set one', () => {
    routeParams = { tags: 'general' };

    expect(params().sort).toBeUndefined();
  });

  // The page's parameters are read before its document reaches the store.
  it('is known for a tag that only the preloaded document has', () => {
    app.data.apiDocument = {
      data: [],
      included: [{ id: '6', type: 'tags', attributes: { slug: 'child', name: 'Child', defaultSort: 'oldest' } }],
    } as any;
    routeParams = { tags: 'Child' };

    try {
      expect(params().sort).toBe('oldest');
    } finally {
      app.data.apiDocument = null;
    }
  });

  it('is ignored when the sort no longer exists', () => {
    // The extension that registered it may simply be disabled for now, and
    // passing it on would have the API reject the request.
    routeParams = { tags: 'stale' };

    expect(params().sort).toBeUndefined();
  });

  /**
   * The sort dropdown leaves the page's own order out of the URL, and names
   * any other. On a tag page, the page's own order is the tag's.
   */
  describe('and the sort dropdown', () => {
    /** The sort in the URL the dropdown sends the reader to. */
    const urlSortAfterChoosing = (sort: string) => {
      let routed: Record<string, string> = {};

      const route = jest.spyOn(app, 'route').mockImplementation(((_name: string, params: Record<string, string>) => {
        routed = params;

        return '/';
      }) as any);

      new GlobalSearchState().changeSort(sort);
      route.mockRestore();

      return routed.sort;
    };

    let current: unknown;

    beforeEach(() => {
      current = app.current;
      (app as any).current = { get: () => 'tag' };
      (m as any).route = { param: (key: string) => routeParams[key], set: () => {} };
    });

    afterEach(() => {
      (app as any).current = current;
    });

    it("lets the reader choose the forum's default order instead of the tag's", () => {
      routeParams = { tags: 'sorted' };

      expect(urlSortAfterChoosing('latest')).toBe('latest');
    });

    it("leaves the tag's own order out of the URL", () => {
      routeParams = { tags: 'sorted', sort: 'latest' };

      expect(urlSortAfterChoosing('az')).toBeUndefined();
    });

    it("leaves the forum's default order out of the URL on a tag without one", () => {
      routeParams = { tags: 'general', sort: 'az' };

      expect(urlSortAfterChoosing('latest')).toBeUndefined();
      expect(urlSortAfterChoosing('newest')).toBe('newest');
    });
  });

  describe('on a tag that has to be requested', () => {
    const settle = () => new Promise((resolve) => setTimeout(resolve, 0));
    const previous: Record<string, any> = {};
    let refreshParams: jest.SpiedFunction<typeof app.discussions.refreshParams>;

    /** Visit the tag's page, which loads its list before the tag has arrived. */
    const visit = async (slug: string, defaultSort: string | null, whileLoading = () => {}, fails = false) => {
      routeParams = { ...routeParams, tags: slug };
      app.current = new PageState(IndexPage);
      app.discussions = new DiscussionListState(params());
      refreshParams = jest.spyOn(app.discussions, 'refreshParams').mockResolvedValue();

      jest.spyOn(app.store, 'find').mockImplementation((async () => {
        await Promise.resolve();

        app.store.pushPayload({
          data: [{ id: slug, type: 'tags', attributes: { slug, name: slug, defaultSort }, relationships: { children: { data: [] } } }],
        } as any);

        if (fails) throw new Error('unavailable');
      }) as any);

      app.currentTag(true);
      whileLoading();
      await settle();
    };

    beforeEach(() => {
      Object.assign(previous, { current: app.current, discussions: app.discussions, search: app.search });
      app.search = new SearchManager(new GlobalSearchState());
    });

    afterEach(() => {
      Object.assign(app, previous);
      jest.restoreAllMocks();
    });

    it('is applied to the list once the tag arrives', async () => {
      routeParams = { page: '2' };
      await visit('late-sorted', 'oldest');

      expect(refreshParams).toHaveBeenCalledTimes(1);
      expect(refreshParams).toHaveBeenCalledWith(expect.objectContaining({ tags: 'late-sorted', sort: 'oldest' }), 2);
    });

    it.each([
      ['the tag has none', 'late-plain', null, {}],
      ['the reader chose a sort', 'late-chosen', 'oldest', { sort: 'newest' }],
    ])('does not reload the list if %s', async (_name, slug, defaultSort, query) => {
      routeParams = query;
      await visit(slug, defaultSort);

      expect(refreshParams).not.toHaveBeenCalled();
    });

    it('names the order of a list that is already in it, without reloading', async () => {
      routeParams = {};
      await visit('late-latest', 'latest');

      expect(refreshParams).not.toHaveBeenCalled();
      expect(app.discussions.getParams().sort).toBe('latest');
    });

    it('is applied if the request fails but the tag came with the discussions', async () => {
      routeParams = {};
      await visit('late-failed', 'oldest', undefined, true);

      expect(refreshParams).toHaveBeenCalledTimes(1);
    });

    it('reloads a text search, which is not in the default order', async () => {
      routeParams = { filter: { q: 'example' } as any };
      await visit('late-searched', 'latest');

      expect(refreshParams).toHaveBeenCalledTimes(1);
    });

    it('is applied if the reader left and came back before the tag arrived', async () => {
      routeParams = {};
      await visit('late-returned', 'oldest', () => (app.current = new PageState(IndexPage)));

      expect(refreshParams).toHaveBeenCalledTimes(1);
    });

    it('does not reload the list once the reader is elsewhere', async () => {
      routeParams = {};
      await visit('late-left', 'oldest', () => (app.current = new PageState(null)));

      expect(refreshParams).not.toHaveBeenCalled();
    });

    it("does not reload another tag's list", async () => {
      routeParams = {};
      await visit('late-switched', 'oldest', () => {
        routeParams = { tags: 'general' };
        app.current = new PageState(IndexPage);
      });

      expect(refreshParams).not.toHaveBeenCalled();
    });
  });
});
