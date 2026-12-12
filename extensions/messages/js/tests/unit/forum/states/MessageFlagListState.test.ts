import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import MessageFlagListState from '../../../../src/forum/states/MessageFlagListState';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => jest.restoreAllMocks());

/** A list whose requests never answer, as one still in flight. */
function pending() {
  const state = new MessageFlagListState();
  const loadPage = jest.spyOn(state as any, 'loadPage').mockReturnValue(new Promise(() => {}));

  return { state, loadPage };
}

describe('when reports come or go', () => {
  it('does not leave a load in flight spinning for good', () => {
    const { state } = pending();

    state.load();
    expect(state.isInitialLoading()).toBe(true);

    state.invalidate();

    expect(state.isInitialLoading()).toBe(false);
    expect(state.isLoading()).toBe(false);
  });

  it('waits to load until the list is opened', () => {
    const { state, loadPage } = pending();

    state.invalidate();

    expect(loadPage).not.toHaveBeenCalled();
  });

  it('loads again from the first page while the list is on screen', () => {
    const { state, loadPage } = pending();
    state.shown = 1;

    state.invalidate();

    expect(loadPage).toHaveBeenCalledWith(1);
    expect(state.isInitialLoading()).toBe(true);
  });
});
