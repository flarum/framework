import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import DiscussionListState from '../../../../src/forum/states/DiscussionListState';

beforeAll(() => bootstrapForum());

describe('DiscussionListState', () => {
  describe('requestParams', () => {
    // Regression test for #4583.
    //
    // Extenders (tags, subscriptions, …) mutate `params.filter` inside a
    // `requestParams` extender callback. If `requestParams` returns
    // `this.params.filter` by reference, those mutations leak back into the
    // stored state — and on the next mount `paramsChanged()` falsely reports
    // a change, wiping the paginated cache and resetting the list to page 1.
    test('does not leak this.params.filter to callers', () => {
      const state = new DiscussionListState({ filter: { tag: 'foo' } } as any);

      const out = state.requestParams() as { filter: Record<string, string> };
      out.filter.injectedByExtender = 'yes';

      expect((state as any).params.filter).toEqual({ tag: 'foo' });
      expect((state as any).params.filter.injectedByExtender).toBeUndefined();
    });
  });

  // The API reports the page size it used as `meta.page.limit`. The list needs
  // it so "Load more" asks for the offset where the preloaded page ended.
  describe('page size', () => {
    afterEach(() => jest.restoreAllMocks());

    const preload = (meta: Record<string, any>) =>
      jest.spyOn(app, 'preloadedApiDocument').mockReturnValue(Object.assign([], { payload: { data: [], meta } }) as any);

    test('is taken from the limit the preloaded response was served with', async () => {
      preload({ page: { total: 40, offset: 0, limit: 21 } });

      const state = new DiscussionListState({});
      await (state as any).loadPage(1);

      expect(state.pageSize).toBe(21);
    });

    test('still honors the legacy `perPage` meta', async () => {
      preload({ perPage: 15 });

      const state = new DiscussionListState({});
      await (state as any).loadPage(1);

      expect(state.pageSize).toBe(15);
    });

    test('falls back to the default without either', async () => {
      preload({});

      const state = new DiscussionListState({});
      await (state as any).loadPage(1);

      expect(state.pageSize).toBe(DiscussionListState.DEFAULT_PAGE_SIZE);
    });

    test('makes "Load more" continue where the preloaded page ended', async () => {
      jest
        .spyOn(app, 'preloadedApiDocument')
        .mockReturnValueOnce(Object.assign([], { payload: { data: [], links: { next: '/' }, meta: { page: { offset: 0, limit: 21 } } } }) as any)
        .mockReturnValue(null as any);
      const find = jest.spyOn(app.store, 'find').mockResolvedValue(Object.assign([], { payload: { data: [] } }) as any);

      const state = new DiscussionListState({});
      await state.refresh();
      await state.loadNext();

      expect(find).toHaveBeenCalledTimes(1);
      expect((find.mock.calls[0][1] as any).page).toMatchObject({ offset: 21, limit: 21 });
    });

    test('is learned from the limit a later request was served with', async () => {
      jest.spyOn(app, 'preloadedApiDocument').mockReturnValue(null as any);
      jest
        .spyOn(app.store, 'find')
        .mockResolvedValue(Object.assign([], { payload: { data: [], meta: { page: { total: 40, offset: 0, limit: 21 } } } }) as any);

      const state = new DiscussionListState({});
      await (state as any).loadPage(1);

      expect(state.pageSize).toBe(21);
    });

    test('lets the API place a later page while it is not known', async () => {
      jest.spyOn(app, 'preloadedApiDocument').mockReturnValue(null as any);
      const find = jest
        .spyOn(app.store, 'find')
        .mockResolvedValue(
          Object.assign([], { payload: { data: [], links: { next: '/' }, meta: { page: { total: 91, offset: 42, limit: 21 } } } }) as any
        );

      const state = new DiscussionListState({});
      await state.refresh(3);
      await state.loadNext();

      expect((find.mock.calls[0][1] as any).page).toMatchObject({ number: 3 });
      expect((find.mock.calls[0][1] as any).page).not.toHaveProperty('offset');
      expect((find.mock.calls[1][1] as any).page).toMatchObject({ offset: 63, limit: 21 });
    });
  });
});

// Discussion lists never show how many discussions match, and counting every
// discussion the actor can see can cost more than the page itself.
describe('DiscussionListState total', () => {
  afterEach(() => jest.restoreAllMocks());

  async function querySentBy(state: DiscussionListState, page: number = 1): Promise<Record<string, any>> {
    jest.spyOn(app, 'preloadedApiDocument').mockReturnValue(null as any);
    const find = jest.spyOn(app.store, 'find').mockResolvedValue(Object.assign([], { payload: { data: [] } }) as any);

    await (state as any).loadPage(page);

    return find.mock.calls[0][1] as any;
  }

  test('asks the API not to count every match', () => {
    expect(new DiscussionListState({}).requestParams().page).toEqual({ total: 0 });
  });

  test('sends the opt-out with every page it loads, searches included', async () => {
    const state = new DiscussionListState({ q: 'hello' });
    state.pageSize = 20;

    const query = await querySentBy(state, 2);

    expect(query.page).toEqual({ total: 0, offset: 20, limit: 20 });
    expect(query.filter).toEqual({ q: 'hello' });
  });

  test('leaves totalItems empty when the API sends no total', async () => {
    const state = new DiscussionListState({});

    await querySentBy(state);

    expect(state.totalItems).toBeNull();
  });
});
