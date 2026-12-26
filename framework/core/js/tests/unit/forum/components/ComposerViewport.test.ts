import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import m from 'mithril';
import { jest } from '@jest/globals';
import Composer from '../../../../src/forum/components/Composer';
import ComposerState from '../../../../src/forum/states/ComposerState';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => {
  jest.restoreAllMocks();
  delete (window as any).visualViewport;
  document.documentElement.className = '';
});

const { NORMAL, FULLSCREEN, MINIMIZED, HIDDEN } = ComposerState.Position;

// jsdom has no visual viewport: this is the part of the page a soft keyboard leaves visible.
const viewport = (height: number, offsetTop = 0, scale = 1) => {
  const target = Object.assign(new EventTarget(), { height, offsetTop, scale });
  Object.defineProperty(window, 'visualViewport', { value: target, configurable: true });
  return target;
};

const composer = (position: string, layout = 'phone') => {
  jest.spyOn(app, 'screen').mockReturnValue(layout as ReturnType<typeof app.screen>);
  const state = new ComposerState();
  state.position = position;
  state.height = 300;
  const component = Object.create(Composer.prototype);
  component.attrs = { state };
  component.state = state;
  component.textEditorBuilt = true;
  const $el = $('<div class="Composer"></div>');
  component.$ = (selector?: string) => (selector ? $el.find(selector) : $el);
  return { state, component, $el };
};

describe('the height of a composer that covers the screen', () => {
  test.each([
    [NORMAL, 'phone'],
    [FULLSCREEN, 'tablet'],
  ])('is what the soft keyboard leaves visible, when %s on a %s', (position, layout) => {
    viewport(384);

    expect(composer(position, layout).state.computedHeight()).toBe(384);
  });

  test('is unchanged by zooming in', () => {
    viewport(357, 0, 2);

    expect(composer(NORMAL).state.computedHeight()).toBe(714);
  });

  test('falls back to the window without a visual viewport', () => {
    Object.defineProperty(document.documentElement, 'clientHeight', { value: 700, configurable: true });

    expect(composer(NORMAL).state.computedHeight()).toBe(700);
  });

  test('leaves a docked composer at the height the user chose', () => {
    viewport(384);
    Object.defineProperty(document.documentElement, 'clientHeight', { value: 700, configurable: true });
    document.body.insertAdjacentHTML('beforeend', '<div id="header"></div>');

    expect(composer(NORMAL, 'tablet').state.computedHeight()).toBe(300);
    document.getElementById('header')!.remove();
  });

  test('leaves a minimized composer to the styles', () => {
    viewport(384);

    expect(composer(MINIMIZED).state.computedHeight()).toBe('');
  });
});

describe('a visible area too short for the usual spacing', () => {
  test.each([
    [NORMAL, 'phone', 110, true],
    [FULLSCREEN, 'tablet', 110, true],
    [NORMAL, 'phone', 384, false],
    [NORMAL, 'tablet', 110, false],
    [MINIMIZED, 'phone', 110, false],
  ])('%s on a %s with %ipx is compact: %s', (position, layout, height, compact) => {
    viewport(height as number);

    expect(composer(position as string, layout as string).state.isCompact()).toBe(compact);
  });
});

describe('the visible area moving under the composer', () => {
  test('keeps the composer inside it', () => {
    viewport(416, 298);
    const { component, $el } = composer(NORMAL);

    component.onviewportchange();

    expect($el[0].style.top).toBe('298px');
    expect($el[0].style.height).toBe('416px');
  });

  // The phone layout puts the header in the composer's padding.
  test('counts the padding towards the height', () => {
    viewport(384);
    const { component, $el } = composer(NORMAL);
    $el.css({ boxSizing: 'border-box', paddingTop: '46px' });

    component.onviewportchange();

    expect($el[0].style.height).toBe('384px');
  });

  test('lets the user pan around a zoomed page', () => {
    viewport(357, 200, 2);
    const { component, $el } = composer(NORMAL);

    component.onviewportchange();

    expect($el[0].style.top).toBe('');
  });

  test('leaves a docked composer alone', () => {
    viewport(384, 100);
    const { component, $el } = composer(NORMAL, 'tablet');

    component.onviewportchange();

    expect($el[0].style.top).toBe('');
    expect($el[0].style.height).toBe('');
  });

  test('redraws when the composer becomes compact', () => {
    viewport(110);
    const redraw = jest.spyOn(m, 'redraw').mockImplementation(() => {});
    const { component, $el } = composer(NORMAL);

    component.onviewportchange();
    expect(redraw).toHaveBeenCalledTimes(1);

    $el.addClass('compact');
    component.onviewportchange();
    expect(redraw).toHaveBeenCalledTimes(1);
  });
});

describe('the page behind the composer', () => {
  const locked = () => document.documentElement.classList.contains('Composer-scrollLock');

  test.each([
    [NORMAL, 'phone', true],
    [MINIMIZED, 'phone', false],
    [HIDDEN, 'phone', false],
    [NORMAL, 'tablet', false],
  ])('%s on a %s stops it scrolling: %s', (position, layout, expected) => {
    composer(position as string, layout as string).component.updateScrollLock();

    expect(locked()).toBe(expected);
  });

  test('stays still behind a full-screen composer on a short screen, not on a tall one', () => {
    const { state, component } = composer(FULLSCREEN, 'tablet');
    const short = jest.spyOn(state, 'isShortScreen').mockReturnValue(true);

    component.updateScrollLock();
    expect(locked()).toBe(true);

    short.mockReturnValue(false);
    component.updateScrollLock();
    expect(locked()).toBe(false);
  });

  // The composer stays hidden until then, for good if the editor can't be loaded.
  test('scrolls until the editor is built', () => {
    const { component } = composer(NORMAL);
    component.textEditorBuilt = false;
    component.updateContainer = () => {};

    component.updateScrollLock();
    expect(locked()).toBe(false);

    component.onTextEditorBuilt();
    expect(locked()).toBe(true);
  });

  // Leaving the page while the first editor loads hides the composer without ever building it.
  test('scrolls again when the composer is hidden before its editor was built', () => {
    const { state, component } = composer(NORMAL);
    component.updateScrollLock();
    component.textEditorBuilt = false;

    state.position = HIDDEN;
    component.onupdate({ dom: component.$()[0], attrs: { state } });

    expect(locked()).toBe(false);
  });
});
