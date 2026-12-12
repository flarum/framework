import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import { app } from '../../../../src/forum';
import ComposerState from '../../../../src/forum/states/ComposerState';

beforeAll(() => bootstrapForum());

// jsdom has no layout: give the window a size, and let `app.screen()` report the layout.
const screen = (layout: string, width: number, height: number) => {
  jest.spyOn(app, 'screen').mockReturnValue(layout as ReturnType<typeof app.screen>);
  Object.defineProperty(window, 'innerWidth', { value: width, configurable: true });
  Object.defineProperty(window, 'innerHeight', { value: height, configurable: true });
  Object.defineProperty(document.documentElement, 'clientHeight', { value: height, configurable: true });
};

const composer = (position: string) => {
  const state = new ComposerState();
  state.mounted = true;
  state.position = position;
  state.body = { attrs: {} };
  return state;
};

afterEach(() => jest.restoreAllMocks());

describe('opening the composer', () => {
  test('goes full screen on a phone held sideways', async () => {
    screen('tablet', 844, 390);
    const state = composer(ComposerState.Position.HIDDEN);

    await state.show();

    expect(state.position).toBe(ComposerState.Position.FULLSCREEN);
    expect(state.isFullScreen()).toBe(true);
  });

  test('restores a minimized composer to full screen on a short screen', async () => {
    screen('tablet', 844, 390);
    const state = composer(ComposerState.Position.MINIMIZED);

    await state.show();

    expect(state.position).toBe(ComposerState.Position.FULLSCREEN);
  });

  test.each([
    ['tablet', 1024, 768],
    ['desktop-hd', 1440, 900],
    ['phone', 390, 844],
    ['phone', 740, 360],
  ])('docks it normally on a %s at %ix%i', async (layout, width, height) => {
    screen(layout, width, height);
    const state = composer(ComposerState.Position.HIDDEN);

    await state.show();

    expect(state.position).toBe(ComposerState.Position.NORMAL);
  });
});

describe('the docked height on a short screen', () => {
  // jsdom has no layout, so the header is given its height.
  beforeAll(() => document.body.insertAdjacentHTML('beforeend', '<div id="header" style="height: 52px"></div>'));
  afterAll(() => document.getElementById('header')!.remove());

  test('leaves the page at least 150px below the header', () => {
    screen('tablet', 844, 390);
    const state = composer(ComposerState.Position.NORMAL);

    state.height = 300;
    expect(state.computedHeight()).toBe(390 - 52 - 150);

    state.height = 50;
    expect(state.computedHeight()).toBe(150);
  });

  test('splits a screen too short for both minimums in half', () => {
    screen('tablet', 800, 320);
    const state = composer(ComposerState.Position.NORMAL);

    state.height = 300;
    expect(state.computedHeight()).toBe((320 - 52) / 2);
  });

  test('is unchanged when only the height shrinks, as a soft keyboard can make it', () => {
    screen('tablet', 1280, 800);
    const state = composer(ComposerState.Position.NORMAL);
    state.screenChanged();

    screen('tablet', 1280, 420);
    state.height = 300;

    expect(state.isShortScreen()).toBe(false);
    expect(state.computedHeight()).toBe(300);
  });

  test('is unchanged where there is height to spare', () => {
    screen('tablet', 1024, 768);
    const state = composer(ComposerState.Position.NORMAL);

    state.height = 300;
    expect(state.computedHeight()).toBe(300);

    state.height = 50;
    expect(state.computedHeight()).toBe(200);

    state.height = 2000;
    expect(state.computedHeight()).toBe(768 - 52);
  });
});

describe('a screen changing shape', () => {
  test('takes a docked composer full screen when it becomes short', () => {
    screen('phone', 390, 844);
    const state = composer(ComposerState.Position.NORMAL);
    state.screenChanged();

    screen('tablet', 844, 390);
    state.screenChanged();

    expect(state.position).toBe(ComposerState.Position.FULLSCREEN);
  });

  test('leaves a docked composer docked while a short screen changes width', () => {
    screen('tablet', 844, 390);
    const state = composer(ComposerState.Position.NORMAL);
    state.screenChanged();

    screen('tablet', 900, 390);
    state.screenChanged();

    expect(state.position).toBe(ComposerState.Position.NORMAL);
  });

  test('takes a full-screen composer out of full screen on a phone', () => {
    screen('phone', 390, 844);
    const state = composer(ComposerState.Position.FULLSCREEN);

    state.screenChanged();

    expect(state.position).toBe(ComposerState.Position.NORMAL);
  });

  test('leaves a minimized composer minimized', () => {
    screen('tablet', 844, 390);
    const state = composer(ComposerState.Position.MINIMIZED);

    state.screenChanged();

    expect(state.position).toBe(ComposerState.Position.MINIMIZED);
  });

  test('docks a composer that went full screen for a short screen once the screen is tall', async () => {
    screen('tablet', 844, 390);
    const state = composer(ComposerState.Position.HIDDEN);
    await state.show();

    screen('tablet', 1280, 800);
    state.screenChanged();

    expect(state.position).toBe(ComposerState.Position.NORMAL);
  });

  test('docks a composer rotated into full screen once the screen is tall again', () => {
    screen('phone', 390, 844);
    const state = composer(ComposerState.Position.NORMAL);
    state.screenChanged();
    screen('tablet', 844, 390);
    state.screenChanged();

    screen('tablet', 1280, 800);
    state.screenChanged();

    expect(state.position).toBe(ComposerState.Position.NORMAL);
  });

  test('leaves full screen the user chose on a tall screen', () => {
    screen('tablet', 844, 390);
    const state = composer(ComposerState.Position.NORMAL);
    state.fullScreen();

    screen('tablet', 1280, 800);
    state.screenChanged();

    expect(state.position).toBe(ComposerState.Position.FULLSCREEN);
  });
});
