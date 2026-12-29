import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import pageScrollLock from '../../../../src/common/utils/PageScrollLock';
import PostStream from '../../../../src/forum/components/PostStream';
import PostStreamState from '../../../../src/forum/states/PostStreamState';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

beforeEach(() => {
  jest.useFakeTimers();
  jest.spyOn(document, 'hasFocus').mockReturnValue(true);
  jest.spyOn(app.composer, 'coversScreen').mockReturnValue(false);
  jest.spyOn(app.composer, 'isVisible').mockReturnValue(false);
});

afterEach(() => {
  jest.useRealTimers();
  jest.restoreAllMocks();
});

function stream() {
  const component: any = Object.create(PostStream.prototype);

  component.stream = { addedAfter: 2, paused: false, pagesLoading: 0 };
  component.settling = false;
  component.hiddenHeight = 0;
  component.computeVisiblePosition = () => ({ startNumber: 1, endNumber: 3 });
  component.isTargetBelowPageEnd = () => false;
  component.emitPosition = jest.fn();

  // What a redraw does, and enough time for what it schedules.
  component.redraw = () => {
    component.positionAddedPosts();
    jest.advanceTimersByTime(3000);
  };

  return component;
}

describe('posts added to the end of the stream', () => {
  test('update the position once, without the reader scrolling', () => {
    const component = stream();

    component.positionAddedPosts();
    expect(component.emitPosition).not.toHaveBeenCalled();

    component.redraw();
    component.redraw();
    expect(component.emitPosition).toHaveBeenCalledTimes(1);
  });

  test.each([
    ['are in another window', () => jest.spyOn(document, 'hasFocus'), false],
    ['write in a composer over the whole screen', () => jest.spyOn(app.composer, 'coversScreen'), true],
    ['have the page moved for the keyboard', () => jest.spyOn(pageScrollLock, 'movedForKeyboard'), true],
  ] as const)('wait while the reader can not see them: they %s', (_, spyOn, hidden) => {
    const spy = spyOn().mockReturnValue(hidden);
    const component = stream();

    component.redraw();
    expect(component.emitPosition).not.toHaveBeenCalled();

    spy.mockReturnValue(!hidden);
    component.redraw();
    expect(component.emitPosition).toHaveBeenCalledTimes(1);
  });

  test('are not counted as read by a position updated for another reason meanwhile', () => {
    const coversScreen = jest.spyOn(app.composer, 'coversScreen').mockReturnValue(true);
    const component = stream();

    component.calculatePosition();
    expect(component.emitPosition).toHaveBeenLastCalledWith(1, 2);

    coversScreen.mockReturnValue(false);
    component.redraw();
    expect(component.emitPosition).toHaveBeenLastCalledWith(1, 3);
  });

  test('update the position again when a docked composer closes', () => {
    const isVisible = jest.spyOn(app.composer, 'isVisible').mockReturnValue(true);
    jest.spyOn(app.composer, 'computedHeight').mockReturnValue(300);
    const component = stream();

    component.redraw();
    component.redraw();
    expect(component.emitPosition).toHaveBeenCalledTimes(1);

    isVisible.mockReturnValue(false);
    component.redraw();
    component.redraw();
    expect(component.emitPosition).toHaveBeenCalledTimes(2);
  });

  test('are flagged once they have loaded', async () => {
    const state: any = Object.create(PostStreamState.prototype);
    state.count = () => 3;
    state.posts = () => [{ number: () => 1 }, { number: () => 2 }];
    state.loadRange = jest.fn(() => Promise.resolve([]));

    await state.syncEnd();

    expect(state.addedAfter).toBe(2);
  });
});
