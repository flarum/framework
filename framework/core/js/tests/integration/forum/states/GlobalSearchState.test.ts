import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import m from 'mithril';
import GlobalSearchState from '../../../../src/forum/states/GlobalSearchState';
import app from '../../../../src/forum/app';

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

/**
 * The server lists a page without an address sort that is not a string or an
 * address filter that is not a map, so the browser must not apply them either.
 */
describe('GlobalSearchState keeps only a well-formed sort and filter from the address', () => {
  test('a sort that is not a string is no sort', () => {
    visit('?sort[]=oldest');

    expect(new GlobalSearchState().stickyParams().sort).toBeUndefined();
  });

  test('a filter that is not a map is no filter', () => {
    visit('?filter=x');

    expect(new GlobalSearchState().stickyParams().filter).toEqual({});
  });

  test('a sort and a filter map pass through', () => {
    visit('?sort=oldest&filter[author]=alice');

    const params = new GlobalSearchState().stickyParams();

    expect(params.sort).toBe('oldest');
    expect(params.filter).toEqual({ author: 'alice' });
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
