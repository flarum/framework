import { jest } from '@jest/globals';
import { app } from '../../../../src/admin';
import Model from '../../../../src/common/Model';
import ResourceDefinition from '../../../../src/common/resource/ResourceDefinition';
import ResourceListState, { type ResourceListOptions } from '../../../../src/common/resource/ResourceListState';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import { patchFilter } from '../../../../src/common/resource/fieldsFromDescriptor';
import ViewPreferences, { type SavedView } from '../../../../src/common/resource/ViewPreferences';
import type { FilterResolver, ResourceDescriptor } from '../../../../src/common/resource/types';
import { bootAdmin, descriptor, fd, flush, schemaDocument } from './fixtures';

class Thing extends Model {}

const things = descriptor([fd('name', 'string', { sortable: true })], {
  sorts: ['name'],
  filters: [
    { key: 'status', kind: 'enum', enum: ['draft', 'live'] },
    { key: 'active', kind: 'boolean' },
    { key: 'brand', kind: 'string' },
  ],
});

function page(ids: string[], total?: number, links: Record<string, unknown> = {}) {
  const models = ids.map((id) => new Thing({ type: 'things', id, attributes: {} }));

  return Object.assign(models, { payload: { data: [], meta: { page: { total } }, links } });
}

function setUrl(query: string) {
  window.history.replaceState(null, '', `/admin#/things${query ? '?' + query : ''}`);
}

const urlQuery = () => decodeURIComponent(window.location.hash.split('?', 2)[1] ?? '');
const ids = (state: ResourceListState<Thing>) => state.getItems().map((item) => item.id());

let find: jest.Mock<any>;

beforeAll(() => {
  bootAdmin();
  app.store.models.things = Thing;
});

beforeEach(async () => {
  find = jest.fn(() => Promise.resolve(page([])));
  setUrl('');
  ViewPreferences.clear();
  window.localStorage.clear();
  await serve(things);
});

afterEach(() => jest.restoreAllMocks());

/** Loads the descriptor through the real store, then stubs the list requests. */
async function serve(described: ResourceDescriptor) {
  jest.restoreAllMocks();
  clearDescriptorCache();
  app.request = jest.fn(() => Promise.resolve(schemaDocument(described))) as any;
  await new ResourceDefinition('things').load();
  jest.spyOn(app.store, 'find').mockImplementation(find as any);
}

async function loaded(options: ResourceListOptions = {}, definition = new ResourceDefinition<Thing>('things')) {
  const state = new ResourceListState(definition, options);
  await state.load();

  return state;
}

function lastParams() {
  const { page, ...params } = (find.mock.calls.at(-1) as any)[1];

  return params;
}

describe('ResourceListState', () => {
  function holdRequests() {
    const requests: ((value: unknown) => void)[] = [];
    find.mockImplementation(() => new Promise((resolve) => requests.push(resolve)));

    return requests;
  }

  test('an unpaginated type is requested whole, without page parameters', async () => {
    await serve({ ...things, pagination: undefined });
    setUrl('sort=name&page=3');

    const state = await loaded();

    expect(find).toHaveBeenLastCalledWith('things', { sort: 'name' });
    expect(urlQuery()).toBe('sort=name');

    await state.goto(2);

    expect(find).toHaveBeenLastCalledWith('things', { sort: 'name' });
    expect(state.currentPage()).toBe(1);
  });

  test('opens with the sort, search, filters and page of the URL, and takes nothing else from it', async () => {
    setUrl('sort=-name&q=knife&filter[status]=live,evil&filter[brand]=a,b&filter[secret]=x&include=groups&page=2');

    await loaded();

    expect(find).toHaveBeenLastCalledWith('things', {
      sort: '-name',
      filter: { q: 'knife', status: 'live', brand: 'a,b' },
      page: { offset: 20, limit: 20 },
    });
  });

  test('ignores an unknown sort and an invalid page', async () => {
    setUrl('sort=secret&page=-9');

    const state = await loaded();
    await state.setSort('-secret');

    expect(find.mock.calls).toEqual([['things', { page: { offset: 0, limit: 20 } }]]);
  });

  test('a changed sort, search or filter goes to the request and the URL, on page 1', async () => {
    setUrl('page=3');
    const state = await loaded();

    await state.setSort('-name');
    await state.setQuery('knife');
    await state.setFilter('status', 'live');

    expect(find).toHaveBeenLastCalledWith('things', { sort: '-name', filter: { q: 'knife', status: 'live' }, page: { offset: 0, limit: 20 } });
    expect(urlQuery()).toBe('sort=-name&q=knife&filter[status]=live');

    await state.clearFilters();

    expect(lastParams().filter).toEqual({ q: 'knife' });

    await state.setQuery('');

    expect(lastParams()).toEqual({ sort: '-name' });
    expect(urlQuery()).toBe('sort=-name');
  });

  test('"No" of a boolean filter is the negated key in the URL and the request', async () => {
    setUrl('filter[-active]=1');
    const state = await loaded();

    expect(state.getFilter('active')).toBe('0');
    expect(lastParams().filter).toEqual({ '-active': '1' });
    expect(urlQuery()).toBe('filter[-active]=1');

    await state.setFilter('active', '1');

    expect(lastParams().filter).toEqual({ active: '1' });
    expect(urlQuery()).toBe('filter[active]=1');
  });

  test('a definition can add a filter and change which ones are negatable', async () => {
    class Custom extends ResourceDefinition<Thing> {
      filters() {
        const filters = super.filters();

        patchFilter(filters, 'active', { negatable: false });
        patchFilter(filters, 'brand', { negatable: true });

        return filters.add('extra', { label: 'Extra', input: { type: 'text' } });
      }
    }

    setUrl('filter[active]=0&filter[-brand]=1&filter[extra]=x');
    await loaded({}, new Custom('things'));

    expect(lastParams().filter).toEqual({ active: '0', '-brand': '1', extra: 'x' });
  });

  test("the definition's query() is merged under the list's parameters", async () => {
    class WithQuery extends ResourceDefinition<Thing> {
      query() {
        return { include: 'category', filter: { archived: '0' } };
      }
    }

    setUrl('filter[status]=draft');
    await loaded({}, new WithQuery('things'));

    expect(lastParams()).toEqual({ include: 'category', filter: { archived: '0', status: 'draft' } });
  });

  test('the response of a superseded request changes neither the rows, the total nor the loading state', async () => {
    find.mockResolvedValue(page(['shown'], 100));
    const state = await loaded();
    const requests = holdRequests();

    const superseded = state.goto(2);
    const current = state.setFilter('brand', 'a');
    requests[0](page(['old'], 200));
    await superseded;

    expect(ids(state)).toEqual(['shown']);
    expect(state.totalItems).toBe(100);
    expect(state.isLoading()).toBe(true);

    requests[1](page(['new'], 1));
    await current;

    expect(ids(state)).toEqual(['new']);
    expect(state.totalItems).toBe(1);
    expect(state.isLoading()).toBe(false);
  });

  test('a page past the last one shows the last page, and is loading until it arrives', async () => {
    setUrl('page=99');
    const requests = holdRequests();
    const state = new ResourceListState(new ResourceDefinition<Thing>('things'));
    const pending = state.load();
    await flush();

    requests[0](page([], 45));
    await flush();

    expect(state.getPages().length).toBe(0);
    expect(state.isInitialLoading()).toBe(true);

    requests[1](page(['last'], 45));
    await pending;

    expect(find).toHaveBeenLastCalledWith('things', { page: { offset: 40, limit: 20 } });
    expect(ids(state)).toEqual(['last']);
    expect(urlQuery()).toBe('page=3');
    expect(state.isLoading()).toBe(false);
  });

  test('without a total, it pages by links and stays on an empty page', async () => {
    setUrl('page=99');
    find.mockResolvedValue(page([], undefined, { next: '…' }));

    const state = await loaded();

    expect(find).toHaveBeenCalledTimes(1);
    expect(state.pageCount()).toBeNull();
    expect(state.currentPage()).toBe(99);
    expect(state.hasNext()).toBe(true);
  });

  test('gotoAfterRemoval() goes back a page only when the removed rows emptied it', async () => {
    find.mockResolvedValue(page(['1', '2']));
    const state = await loaded();

    await state.goto(3);
    await state.gotoAfterRemoval();
    expect(state.currentPage()).toBe(3);

    await state.gotoAfterRemoval(2);
    expect(state.currentPage()).toBe(2);
  });

  test('only selectable records of the page are selected, until the page changes', async () => {
    find.mockResolvedValue(page(['1', '2']));
    const state = await loaded();

    const selected = () => state.selectedModels().map((model) => model.id());

    state.setPageSelected(true, (model) => model.id() !== '2');
    state.setSelected('9', true);
    expect(selected()).toEqual(['1']);

    await state.goto(2);
    expect(selected()).toEqual([]);
  });

  test.each([
    ['syncUrl: false uses neither the URL nor the saved view', { syncUrl: false }, {}, 'q=x'],
    ['persist: false uses the URL only', { persist: false }, { filter: { q: 'x' } }, 'q=x&filter[brand]=a'],
  ])('%s', async (_, options, params, url) => {
    setUrl('q=x');
    ViewPreferences.save('things', { sort: 'name' });

    const state = await loaded(options);
    expect(lastParams()).toEqual(params);

    await state.setFilter('brand', 'a');
    expect(ViewPreferences.load('things')).toEqual({ sort: 'name' });
    expect(urlQuery()).toBe(url);
  });

  describe('with filter defaults and a saved view', () => {
    const [status, active] = things.filters!;
    const scope = { key: 'scope', kind: 'enum' as const, enum: ['mine', 'all'], required: true };

    beforeEach(() => serve({ ...things, filters: [{ ...status, default: 'live', negatable: true }, active, { ...scope, default: 'mine' }] }));

    test.each<[string, string, SavedView, Record<string, unknown>]>([
      ['the defaults', '', {}, { filter: { status: 'live', scope: 'mine' } }],
      [
        'the saved view without what is no longer offered, and the defaults it does not name',
        '',
        { sort: '-gone', filter: { active: '0', scope: 'all,gone', gone: 'x' } },
        { filter: { '-active': '1', status: 'live', scope: 'all' } },
      ],
      ['the saved view when the URL has only a search', 'q=x', { sort: 'name' }, { sort: 'name', filter: { q: 'x', status: 'live', scope: 'mine' } }],
      ['a default the user cleared left out', '', { filter: { status: '' } }, { filter: { scope: 'mine' } }],
      [
        'the URL over the saved view',
        'filter[active]=0',
        { sort: 'name', filter: { active: '1' } },
        { filter: { '-active': '1', status: 'live', scope: 'mine' } },
      ],
      [
        'no default for a filter the saved view names and the URL does not',
        'filter[active]=0',
        { filter: { status: 'draft' } },
        { filter: { '-active': '1', scope: 'mine' } },
      ],
      ['the default for a value in the URL that is not offered', 'filter[status]=gone', {}, { filter: { status: 'live', scope: 'mine' } }],
      ['the default for a "No" that is not offered', 'filter[-status]=1', {}, { filter: { status: 'live', scope: 'mine' } }],
      [
        'the saved value of a required filter for one that is not offered',
        'filter[scope]=gone',
        { filter: { scope: 'all' } },
        { filter: { status: 'live', scope: 'all' } },
      ],
    ])('opens with %s', async (_, url, saved, params) => {
      ViewPreferences.save('things', saved);
      setUrl(url);

      await loaded();

      expect(lastParams()).toEqual(params);
    });

    test.each(['{', 'null', '{"sort":{"x":1},"filter":[1,2]}'])('ignores the malformed saved view %s', async (raw) => {
      window.localStorage.setItem(ViewPreferences.key('things'), raw);

      await loaded();

      expect(lastParams()).toEqual({ filter: { status: 'live', scope: 'mine' } });
    });

    test('a cleared default stays cleared in the URL', async () => {
      const state = await loaded();
      await state.setFilter('status', '');

      ViewPreferences.clear();
      window.localStorage.clear();
      await loaded();

      expect(lastParams().filter).toEqual({ scope: 'mine' });
    });

    test('saves the filters and sort once changed, but no search', async () => {
      setUrl('filter[active]=1');
      const state = await loaded();

      expect(ViewPreferences.load('things')).toBeNull();

      await state.setSort('-name');
      await state.setQuery('ab');
      await state.setFilter('status', '');

      expect(ViewPreferences.load('things')).toEqual({ sort: '-name', filter: { active: '1', scope: 'mine', status: '' } });
    });

    test('a required filter cannot be cleared', async () => {
      const state = await loaded();

      await state.setFilter('scope', 'all');
      await state.setFilter('scope', '');
      expect(state.getFilter('scope')).toBe('all');

      await state.clearFilters();
      expect(lastParams().filter).toEqual({ scope: 'all' });
    });

    test('a required filter without a default or an offered value is left out of the request', async () => {
      await serve({ ...things, filters: [scope] });
      ViewPreferences.save('things', { filter: { scope: 'gone' } });

      await loaded();

      expect(lastParams()).toEqual({});
    });
  });
});

describe('ResourceDefinition.filters', () => {
  test('each described filter gets an input, a label and whether it is negatable', async () => {
    await serve(
      descriptor([fd('status', 'string'), fd('active', 'boolean')], {
        filters: [
          { key: 'status', kind: 'enum', enum: ['draft'] },
          { key: 'active', kind: 'boolean' },
          { key: 'flag', kind: 'boolean', label: 'Is flagged', negatable: false },
          { key: 'mainGroup', kind: 'relationship', related: 'groups', negatable: true },
          { key: 'brand', kind: 'string' },
        ],
      })
    );

    expect((await new ResourceDefinition('things').load()).filters().toArray()).toMatchObject([
      { label: 'Status', negatable: false, input: { type: 'enum', choices: [['draft', 'draft']] } },
      { label: 'Active', negatable: true, input: { type: 'tri-state' } },
      { label: 'Is flagged', negatable: false },
      { label: 'Main group', negatable: true, input: { type: 'relation', related: 'groups' } },
      { label: 'Brand', negatable: false, input: { type: 'text' } },
    ]);
  });

  test('a filter resolver of higher priority wins; null falls through', async () => {
    class BrandDefinition extends ResourceDefinition {
      filterResolvers() {
        const resolver: FilterResolver = (filter) => (filter.key === 'brand' ? { type: 'search' } : null);

        return super.filterResolvers().add('brand', resolver, 100);
      }
    }

    const filters = (await new BrandDefinition('things').load()).filters();

    expect(filters.get('brand').input).toEqual({ type: 'search' });
    expect(filters.get('active').input).toEqual({ type: 'tri-state' });
  });
});
