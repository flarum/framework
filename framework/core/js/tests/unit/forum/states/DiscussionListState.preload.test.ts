import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import DiscussionListState from '../../../../src/forum/states/DiscussionListState';
import { makeDiscussion } from '../../../factory';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

let requests: any[];
const originalRequest = app.request;

beforeEach(() => {
  app.store.data = {};
  requests = [];
  app.initialRoute = window.location.href;

  app.request = ((options: any) => {
    requests.push(options.params);

    return Promise.resolve({ data: [makeDiscussion({ id: '2' })], links: {}, meta: {} });
  }) as any;
});

afterAll(() => {
  app.request = originalRequest;
});

/**
 * Stand in for a page the server rendered with a list of discussions
 * preloaded: what `Forum\Content\Index` puts in the payload for `?q=`, a plain
 * text search, since the server doesn't know the frontend's gambits.
 */
function preload(doc: { data?: any[]; meta?: Record<string, any> } = {}) {
  app.data.apiDocument = {
    data: doc.data ?? [makeDiscussion({ id: '1' })],
    links: {},
    meta: doc.meta ?? { perPage: 20 },
  } as any;
}

function listedIds(state: DiscussionListState): string[] {
  return state.getPages().flatMap((page) => page.items.map((discussion) => discussion.id()!));
}

describe('DiscussionListState first load from a preloaded document (#5460)', () => {
  test('uses the preloaded document for a list without a search', async () => {
    preload();

    const state = new DiscussionListState({});
    await state.refresh();

    expect(requests).toEqual([]);
    expect(listedIds(state)).toEqual(['1']);
  });

  test('uses the preloaded document for a plain text search', async () => {
    preload();

    const state = new DiscussionListState({ q: 'hello world' });
    await state.refresh();

    expect(requests).toEqual([]);
    expect(listedIds(state)).toEqual(['1']);
  });

  test('requests the gambit-parsed filters for a search holding a gambit', async () => {
    preload();

    const state = new DiscussionListState({ q: 'author:mod hello' });
    await state.refresh();

    expect(requests).toHaveLength(1);
    expect(requests[0].filter).toMatchObject({ author: 'mod', q: 'hello' });
    expect(listedIds(state)).toEqual(['2']);
  });

  test('takes the preloaded document even when it requests the list again, so no later load reuses it', async () => {
    preload();

    await new DiscussionListState({ q: 'author:mod' }).refresh();

    expect(app.data.apiDocument).toBeNull();
  });

  test('requests the right page of a search holding a gambit loaded beyond page 1', async () => {
    preload();

    const state = new DiscussionListState({ q: 'author:mod' } as any);
    await state.refresh(3);

    expect(requests).toHaveLength(1);
    expect(requests[0].page).toMatchObject({ offset: 40, limit: 20 });
  });

  test('sets totalItems to 0 when the preloaded document reports meta.page.total of 0', async () => {
    preload({ data: [], meta: { page: { total: 0, limit: 20 } } });

    const state = new DiscussionListState({ q: 'no-matches' });
    await state.refresh();

    expect(requests).toEqual([]);
    expect(state.totalItems).toBe(0);
  });

  test('sets totalItems from the preloaded document and leaves it null when omitted', async () => {
    preload({ meta: { page: { total: 42, limit: 20 } } });

    const withTotal = new DiscussionListState({});
    await withTotal.refresh();
    expect(withTotal.totalItems).toBe(42);

    preload({ meta: { perPage: 20 } });

    const withoutTotal = new DiscussionListState({});
    await withoutTotal.refresh();
    expect(withoutTotal.totalItems).toBeNull();
  });

  test.each([
    ['a single discussion', makeDiscussion({ id: '1' })],
    ['a list of another type', [{ type: 'tags', id: '1', attributes: {} }]],
  ])('requests the list and leaves the document for its own page when it is %s', async (_, data) => {
    app.data.apiDocument = { data };
    const document = app.data.apiDocument;

    const state = new DiscussionListState({});
    await state.revalidate();

    expect(requests).toHaveLength(1);
    expect(listedIds(state)).toEqual(['2']);
    expect(app.data.apiDocument).toBe(document);

    app.data.apiDocument = null;
  });
});
