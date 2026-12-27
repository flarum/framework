import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import m from 'mithril';
import GlobalSearchState from '../../../../src/forum/states/GlobalSearchState';
import DiscussionListState from '../../../../src/forum/states/DiscussionListState';
import Discussion from '../../../../src/common/models/Discussion';
import app from '../../../../src/forum/app';
import { makeDiscussion } from '../../../factory';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

const originalRouteParam = m.route.param;

const visit = (search: string) => {
  window.history.replaceState(null, '', `/${search}`);
  m.route.param = ((key?: string) => {
    const params = m.parseQueryString(window.location.search);

    return key ? params[key] : params;
  }) as typeof m.route.param;
};

afterEach(() => {
  m.route.param = originalRouteParam;
  window.history.replaceState(null, '', '/');
});

/**
 * A search arrives in the address from outside the forum: a browser's
 * address bar sends `?q=hello+world`. The router reads the address the way
 * Mithril parses a query string, which keeps the "+" and turns "true" and
 * "false" into booleans.
 */
describe('GlobalSearchState reads the search from the address', () => {
  test('a "+" is a space', () => {
    visit('?q=hello+world');

    expect(new GlobalSearchState().params().q).toBe('hello world');
  });

  test('an encoded "+" is a plus', () => {
    visit('?q=c%2B%2B');

    expect(new GlobalSearchState().params().q).toBe('c++');
  });

  test.each(['true', 'false'])('a search for "%s" is text', (word) => {
    visit(`?q=${word}`);

    expect(new GlobalSearchState().params().q).toBe(word);
  });

  test('a filter that discussions and users share is shown once', () => {
    visit('?q=hello&filter[group]=mods&filter[-author]=behz');

    expect((new GlobalSearchState() as any).searchToQuery()).toBe('hello group:mods -author:behz');
  });

  test('no search is none', () => {
    visit('?sort=newest');

    expect(new GlobalSearchState().params().q).toBeUndefined();
  });
});

describe('GlobalSearchState keeps only a well-formed sort and filter from the address', () => {
  test('a sort that is not a string is no sort', () => {
    visit('?sort[]=oldest');

    expect(new GlobalSearchState().stickyParams()).toHaveProperty('sort', undefined);
  });

  test.each(['true', 'false'])('a sort of "%s" is text', (word) => {
    visit(`?sort=${word}`);

    expect(new GlobalSearchState().stickyParams().sort).toBe(word);
  });

  test('a filter that is not a map is no filter', () => {
    visit('?filter=x');

    expect(new GlobalSearchState().stickyParams().filter).toEqual({});
  });

  test('a filter list is no filter', () => {
    visit('?filter[]=x');

    expect(new GlobalSearchState().stickyParams().filter).toEqual({});
  });

  test('a filter list keeps its named keys, as the server does', () => {
    visit('?filter[]=x&filter[author]=alice');

    expect(new GlobalSearchState().stickyParams().filter).toEqual({ author: 'alice' });
  });

  test('a sort and a filter map pass through', () => {
    visit('?sort=oldest&filter[author]=alice');

    const params = new GlobalSearchState().stickyParams();

    expect(params.sort).toBe('oldest');
    expect(params.filter).toEqual({ author: 'alice' });
  });
});

describe('GlobalSearchState gives the discussion list its parameters', () => {
  afterEach(() => jest.restoreAllMocks());

  test('a list sorted oldest first reloads unsorted when the address drops its sort', async () => {
    jest.spyOn(app, 'preloadedApiDocument').mockReturnValue(null as any);
    const find = jest
      .spyOn(app.store, 'find')
      .mockResolvedValue(Object.assign([new Discussion(makeDiscussion({ id: '1' }))], { payload: { data: [] } }) as any);
    const list = new DiscussionListState({});

    visit('?sort=oldest');
    await list.refreshParams(new GlobalSearchState().stickyParams(), 1);

    visit('');
    await list.refreshParams(new GlobalSearchState().stickyParams(), 1);

    expect(find).toHaveBeenCalledTimes(2);
    expect((find.mock.calls[1][1] as any).sort).toBeUndefined();
  });
});

describe('GlobalSearchState writes filters back as gambits', () => {
  const query = (filter: Record<string, string>) => (new GlobalSearchState() as any).searchToQuery.call({ params: () => ({ q: 'hello', filter }) });

  test('post filters, such as a source, come back', () => {
    expect(query({ source: 'mcp' })).toBe('hello source:mcp');
    expect(query({ '-source': 'api' })).toBe('hello -source:api');
  });

  test('a key both discussions and posts filter on is written once', () => {
    expect(query({ author: 'alice' })).toBe('hello author:alice');
  });

  test('discussion, user and post filters together are each written once', () => {
    expect(query({ group: 'mods', author: 'alice', source: 'mcp' })).toBe('hello group:mods author:alice source:mcp');
  });
});
