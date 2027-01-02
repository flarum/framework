import { jest } from '@jest/globals';
import { app } from '../../../../src/admin';
import { clearDescriptorCache } from '../../../../src/common/resource/descriptor';
import RelationInput from '../../../../src/common/resource/inputs/RelationInput';
import RelationOptions from '../../../../src/common/resource/inputs/RelationOptions';
import Stream from '../../../../src/common/utils/Stream';
import { bootAdmin, descriptor, requestError } from './fixtures';

type Loader = RelationOptions | RelationInput;

const LOADERS: [string, () => Loader][] = [
  ['RelationOptions', () => new RelationOptions('groups', 2)],
  ['RelationInput', () => Object.assign(new RelationInput(), { attrs: { type: 'groups', multiple: true, stream: Stream([]), pageSize: 2 } as any })],
];

const page = (ids: string[], next = false) =>
  Object.assign(
    ids.map((id) => ({ id: () => id })),
    { payload: { links: next ? { next: '…' } : {} } }
  );
const ids = (loader: Loader) => loader.items.map((item) => item.id());

let schema: jest.Mock<() => Promise<any>>;
let list: jest.Mock<(params: any) => Promise<any>>;
let logged: jest.Spied<typeof console.error>;

beforeAll(() => bootAdmin());

beforeEach(() => {
  clearDescriptorCache();
  jest.useFakeTimers();

  schema = jest.fn(async () => descriptor([]));
  list = jest.fn(async () => page(['1', '2'], true));
  logged = jest.spyOn(console, 'error').mockImplementation(() => {});
  jest
    .spyOn(app.store, 'find')
    .mockImplementation((async (type: string, params: any) =>
      type === 'resource-schemas' ? { payload: { data: { attributes: await schema() } } } : list(params)) as any);
});

afterEach(() => {
  jest.useRealTimers();
  jest.restoreAllMocks();
});

describe.each(LOADERS)('%s', (_, create) => {
  let loader: Loader;

  beforeEach(() => (loader = create()));

  test('requests an unpaginated type whole, without page parameters', async () => {
    schema.mockResolvedValue(descriptor([], { pagination: undefined }));
    list.mockResolvedValue(page(Array.from({ length: 25 }, (_, index) => String(index))));
    loader.query = 'mod';

    await loader.loadItems();

    expect(list.mock.calls).toEqual([[{ filter: { q: 'mod' } }]]);
    expect(loader.items).toHaveLength(25);
    expect(loader.hasMore).toBe(false);
  });

  test('loads a paginated type page by page, each record once', async () => {
    list.mockResolvedValueOnce(page(['1', '2'], true)).mockResolvedValueOnce(page(['2', '3']));

    await loader.loadItems();
    expect(loader.hasMore).toBe(true);
    await loader.loadMore();

    expect(list.mock.calls).toEqual([[{ page: { offset: 0, limit: 2 } }], [{ page: { offset: 2, limit: 2 } }]]);
    expect(ids(loader)).toEqual(['1', '2', '3']);
    expect(loader.hasMore).toBe(false);
  });

  test('pages when the descriptor cannot be loaded, and asks for that once', async () => {
    schema.mockRejectedValue({ status: 403 });

    await loader.loadItems();
    await loader.loadMore();

    expect(schema).toHaveBeenCalledTimes(1);
    expect(list).toHaveBeenLastCalledWith({ page: { offset: 2, limit: 2 } });
  });

  test('a typed search drops the response still on its way', async () => {
    let respond!: (response: unknown) => void;
    list.mockReturnValueOnce(new Promise((resolve) => (respond = resolve))).mockResolvedValueOnce(page(['3']));

    const late = loader.loadItems();
    loader.search('x');
    respond(page(['1'], true));
    await late;

    expect(loader).toMatchObject({ items: [], hasMore: false, isLoading: false });

    await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);
    expect(ids(loader)).toEqual(['3']);
  });

  test('a late error is printed, but does not mark newer results as failed', async () => {
    const error = new TypeError('broken fetchPage()');
    let fail!: (error: unknown) => void;
    list.mockReturnValueOnce(new Promise((_, reject) => (fail = reject)));

    const late = loader.loadItems();
    await loader.loadItems();
    fail(error);
    await late;

    expect(loader.failed).toBe(false);
    expect(logged.mock.calls.flat()).toContain(error);
  });

  test('a new load takes the error away at once, a retry keeps it while it loads', async () => {
    list.mockRejectedValue(requestError());

    for (const [method, failed] of [
      ['loadItems', false],
      ['loadMore', false],
      ['retry', true],
    ] as const) {
      await loader.loadItems();
      expect(loader.failed).toBe(true);

      const load = loader[method]();
      expect(loader.failed).toBe(failed);
      await load;
    }

    expect(logged).not.toHaveBeenCalled();
  });

  test('a typed search takes the error and "Load more" away at once, and is sent once', async () => {
    list.mockResolvedValueOnce(page(['1', '2'], true)).mockRejectedValueOnce(requestError());
    await loader.loadItems();
    await loader.loadMore();
    expect(loader.failed).toBe(true);

    loader.search('x');
    expect(loader).toMatchObject({ failed: false, hasMore: false });

    await loader.loadItems();
    await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);
    expect(list).toHaveBeenCalledTimes(3);
  });

  test('retrying a failed search shows its first page only', async () => {
    await loader.loadItems();
    list.mockRejectedValueOnce(requestError()).mockResolvedValueOnce(page(['3']));
    loader.search('x');
    await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);
    expect(loader.failed).toBe(true);

    await loader.retry();

    expect(list).toHaveBeenLastCalledWith({ filter: { q: 'x' }, page: { offset: 0, limit: 2 } });
    expect(ids(loader)).toEqual(['3']);
    expect(loader.failed).toBe(false);
  });

  test('retrying a failed "Load more" adds the next page', async () => {
    await loader.loadItems();
    list.mockRejectedValueOnce(requestError()).mockResolvedValueOnce(page(['3']));
    await loader.loadMore();
    expect(ids(loader)).toEqual(['1', '2']);

    await loader.retry();

    expect(ids(loader)).toEqual(['1', '2', '3']);
  });
});

test('ensureLoaded() requests only what is neither loaded nor loading', async () => {
  const options = new RelationOptions('groups');
  list.mockRejectedValueOnce(requestError());

  options.ensureLoaded();
  options.ensureLoaded();
  await jest.advanceTimersByTimeAsync(0);
  expect(list).toHaveBeenCalledTimes(1);

  options.ensureLoaded();
  await jest.advanceTimersByTimeAsync(0);
  options.ensureLoaded();
  expect(list).toHaveBeenCalledTimes(2);

  options.search('x');
  options.ensureLoaded();
  await jest.advanceTimersByTimeAsync(RelationInput.SEARCH_DELAY);
  expect(list).toHaveBeenCalledTimes(3);
});

test('RelationOptions offers no search for a type registered as unsearchable', () => {
  expect(new RelationOptions('groups').searchable()).toBe(false);
  expect(new RelationOptions('categories').searchable()).toBe(true);
});
