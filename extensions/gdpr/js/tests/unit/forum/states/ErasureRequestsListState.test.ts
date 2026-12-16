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
});
