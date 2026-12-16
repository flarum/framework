import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from 'flarum/forum/app';

import TagListState from '../../../src/common/states/TagListState';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => jest.restoreAllMocks());

describe('TagListState', () => {
  it('asks for the tags again after a failure', async () => {
    const find = jest.spyOn(app.store, 'find').mockRejectedValueOnce(new Error('unavailable'));
    const state = new TagListState();

    await expect(state.load()).rejects.toThrow('unavailable');

    find.mockResolvedValueOnce([] as any);
    await state.load();

    expect(find).toHaveBeenCalledTimes(2);
  });

  it('waits for a request in flight instead of repeating it or taking the tags as loaded', async () => {
    let respond!: (tags: unknown) => void;
    const find = jest.spyOn(app.store, 'find').mockReturnValueOnce(new Promise((resolve) => (respond = resolve)) as any);
    const state = new TagListState();
    const loaded = jest.fn();

    state.load(['parent']);
    const second = state.load().then(loaded);
    await new Promise((resolve) => setTimeout(resolve, 0));
    expect(loaded).not.toHaveBeenCalled();

    respond([]);
    await second;

    expect(find).toHaveBeenCalledTimes(1);
  });

  it('asks for what the request in flight did not include once it is done', async () => {
    const find = jest.spyOn(app.store, 'find').mockResolvedValue([] as any);
    const state = new TagListState();

    await Promise.all([state.load(['parent']), state.load(['parent', 'children'])]);

    expect(find.mock.calls.map(([, params]: any) => params.include)).toEqual(['parent', 'children']);
  });

  it('fails every load waiting for a request that fails, without repeating it', async () => {
    const find = jest.spyOn(app.store, 'find').mockRejectedValue(new Error('unavailable'));
    const state = new TagListState();

    const results = await Promise.allSettled([state.load(['parent']), state.load(), state.load(['children'])]);

    expect(results.map(({ status }) => status)).toEqual(['rejected', 'rejected', 'rejected']);
    expect(find).toHaveBeenCalledTimes(1);
  });

  it('asks only for the includes it has not loaded', async () => {
    const find = jest.spyOn(app.store, 'find').mockResolvedValue([] as any);
    const state = new TagListState();

    await state.load(['parent']);
    await state.load(['parent']);
    await state.load(['parent', 'children']);

    expect(find.mock.calls.map(([, params]: any) => params.include)).toEqual(['parent', 'children']);
  });
});
