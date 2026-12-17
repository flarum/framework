import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { dirname, resolve } from 'path';
import { fileURLToPath } from 'url';

import ErasureRequestsListState from '../../../../src/forum/states/ErasureRequestsListState';

const coreJsDir = resolve(dirname(fileURLToPath(import.meta.url)), '../../../../../../../framework/core/js');

beforeAll(() => {
  const cwd = process.cwd();

  try {
    process.chdir(coreJsDir);
    bootstrapForum();
  } finally {
    process.chdir(cwd);
  }

  app.boot();
});

describe('ErasureRequestsListState', () => {
  it.each([
    [2, 2],
    [0, 1],
  ])('with %i requests waiting, opening the list twice loads it %i time(s)', async (count, loads) => {
    app.forum.pushAttributes({ erasureRequestCount: count });
    const find = jest.spyOn(app.store, 'find').mockImplementation((async () => Object.assign([{}], { payload: {} })) as any);
    find.mockClear();

    const state = new ErasureRequestsListState();
    await state.load();
    await state.load();

    expect(find).toHaveBeenCalledTimes(loads);
    expect(find.mock.calls.every(([, params]: any) => params.page.offset === 0)).toBe(true);
    expect(state.getPages()).toHaveLength(1);
  });

  describe('the count of waiting requests', () => {
    const page = (requests: object[], total: number) =>
      jest.spyOn(app.store, 'find').mockImplementation((async () => Object.assign([...requests], { payload: { meta: { page: { total } } } })) as any);
    const count = () => app.forum.attribute('erasureRequestCount');

    it.each([0, 2, 25])('follows the server when the list loads (%i waiting)', async (total) => {
      app.forum.pushAttributes({ erasureRequestCount: 3 });
      page([{}], total);

      await new ErasureRequestsListState().load();

      expect(count()).toBe(total);
    });

    it('drops by one when a request is handled, which leaves the list without asking the server', async () => {
      const [first, second] = [{}, {}] as any[];
      const find = page([first, second], 2);
      const state = new ErasureRequestsListState();
      await state.load();
      find.mockClear();

      state.handled(first);

      expect(count()).toBe(1);
      expect(state.getPages()[0].items).toHaveLength(1);
      expect(state.getPages()[0].items[0]).toBe(second);
      expect(find).not.toHaveBeenCalled();
    });

    it('does not drop again for a request the server had already left out', async () => {
      const [first, second] = [{}, {}] as any[];
      page([first, second], 2);
      const state = new ErasureRequestsListState();
      await state.load();
      page([second], 1);
      await state.load();

      state.handled(first);

      expect(count()).toBe(1);
    });

    it('loads the requests still waiting once every loaded one is handled', async () => {
      const [first, next] = [{}, {}] as any[];
      page([first], 2);
      const state = new ErasureRequestsListState();
      await state.load();
      page([next], 1);

      state.handled(first);
      await new Promise((done) => setTimeout(done, 0));

      expect(state.getPages()).toHaveLength(1);
      expect(state.getPages()[0].items[0]).toBe(next);
      expect(count()).toBe(1);
    });
  });

  it('continues after the requests it still holds, so that handling some skips none', async () => {
    const [first, second] = [{}, {}] as any[];
    const find = jest
      .spyOn(app.store, 'find')
      .mockImplementation((async () => Object.assign([first, second], { payload: { links: { next: '#' }, meta: { page: { total: 3 } } } })) as any);
    const state = new ErasureRequestsListState();
    await state.load();
    state.handled(first);
    find.mockClear();

    await state.loadNext();

    expect((find.mock.calls[0] as any)[1].page.offset).toBe(1);
  });

  it('asks again after the list was emptied', async () => {
    const find = jest
      .spyOn(app.store, 'find')
      .mockImplementation((async () => Object.assign([], { payload: { meta: { page: { total: 0 } } } })) as any);
    const state = new ErasureRequestsListState();
    await state.load();
    find.mockClear();

    await state.load();

    expect(find).toHaveBeenCalledTimes(1);
    expect(state.getPages()).toHaveLength(1);
  });
});
