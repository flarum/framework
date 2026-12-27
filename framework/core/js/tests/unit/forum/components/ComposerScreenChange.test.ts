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

afterEach(() => jest.restoreAllMocks());

const composer = () => {
  const state = new ComposerState();
  const component = Object.create(Composer.prototype);
  component.attrs = { state };
  component.state = state;
  jest.spyOn(component, 'updateHeight').mockImplementation(() => {});
  jest.spyOn(state, 'screenChanged').mockImplementation(() => {});
  return { state, component };
};

const resizeTo = (component: any, width: number, height: number) => {
  Object.defineProperty(window, 'innerWidth', { value: width, configurable: true });
  Object.defineProperty(window, 'innerHeight', { value: height, configurable: true });
  component.onresize();
};

const transition = (from: string, to: string, layout = 'tablet', screenTransition = false) => {
  const { state, component } = composer();
  jest.spyOn(app, 'screen').mockReturnValue(layout as ReturnType<typeof app.screen>);
  // The inline `top` that the phone layout sets on iOS Safari.
  const $el = $('<div style="top: 2400px"></div>');
  component.$ = () => $el;
  for (const method of ['show', 'focus', 'updateBodyPadding']) jest.spyOn(component, method).mockImplementation(() => {});
  component.prevPosition = from;
  component.screenTransition = screenTransition;
  state.position = to;
  component.animatePositionChange();
  return { component, $el };
};

describe('resizing the window under the composer', () => {
  test('fits the composer to a screen that turned', () => {
    const { state, component } = composer();

    resizeTo(component, 390, 844);
    resizeTo(component, 844, 390);

    expect(state.screenChanged).toHaveBeenCalledTimes(2);
  });

  // A soft keyboard opening on a tall tablet mustn't throw the composer into full screen.
  test('leaves the composer alone when only the height changes', () => {
    const { state, component } = composer();

    resizeTo(component, 1024, 768);
    resizeTo(component, 1024, 420);

    expect(state.screenChanged).toHaveBeenCalledTimes(1);
  });

  // Rotated while the keyboard was up: the screen must be looked at again once it closes.
  test('looks at the screen again when the window grows taller', () => {
    const { state, component } = composer();

    resizeTo(component, 844, 390);
    resizeTo(component, 1280, 450);
    resizeTo(component, 1280, 800);

    expect(state.screenChanged).toHaveBeenCalledTimes(3);
  });
});

describe('moving the composer into and out of full screen', () => {
  test.each([ComposerState.Position.HIDDEN, ComposerState.Position.MINIMIZED])('reveals a composer that goes full screen from %s', (from) => {
    const { component, $el } = transition(from, ComposerState.Position.FULLSCREEN);

    // `oncreate` hides the composer: without `show()` it would stay hidden.
    expect(component.show).toHaveBeenCalledWith(true);
    expect($el[0].style.top).toBe('');
  });

  test('resizes and focuses a docked composer that goes full screen', () => {
    const { component, $el } = transition(ComposerState.Position.NORMAL, ComposerState.Position.FULLSCREEN);

    expect($el[0].style.top).toBe('');
    expect(component.show).not.toHaveBeenCalled();
    expect(component.updateHeight).toHaveBeenCalled();
    expect(component.focus).toHaveBeenCalled();
  });

  test('opens as phones do when it leaves full screen on a phone', () => {
    expect(transition(ComposerState.Position.FULLSCREEN, ComposerState.Position.NORMAL, 'phone').component.show).toHaveBeenCalledWith(true);
  });

  test('resizes the page padding when it docks on a wider screen', () => {
    const { component, $el } = transition(ComposerState.Position.FULLSCREEN, ComposerState.Position.NORMAL);

    expect($el[0].style.top).toBe('');

    expect(component.show).not.toHaveBeenCalled();
    expect(component.updateHeight).toHaveBeenCalled();
    expect(component.updateBodyPadding).toHaveBeenCalled();
  });
});

describe('a rotation that moves the composer', () => {
  test.each([
    [ComposerState.Position.NORMAL, ComposerState.Position.FULLSCREEN, 'tablet'],
    [ComposerState.Position.FULLSCREEN, ComposerState.Position.NORMAL, 'tablet'],
  ])('leaves focus where it is going from %s to %s', (from, to, layout) => {
    const { component } = transition(from, to, layout, true);

    expect(component.focus).not.toHaveBeenCalled();
  });

  test('opens a phone composer without focusing it', () => {
    const { component } = transition(ComposerState.Position.FULLSCREEN, ComposerState.Position.NORMAL, 'phone', true);

    expect(component.show).toHaveBeenCalledWith(false);
  });
});

describe('a docked composer changing layout', () => {
  const rotate = (from: string, to: string) => {
    const { state, component } = composer();
    const screen = jest.spyOn(app, 'screen').mockReturnValue(from as ReturnType<typeof app.screen>);
    const $el = $('<div style="top: 2400px"></div>');
    component.$ = () => $el;
    for (const method of ['show', 'hideBackdrop']) jest.spyOn(component, method).mockImplementation(() => {});
    state.position = ComposerState.Position.NORMAL;
    component.screenChanged();
    screen.mockReturnValue(to as ReturnType<typeof app.screen>);
    component.screenChanged();
    return { component, $el };
  };

  // The phone layout positions the composer and puts the backdrop behind it.
  test('opens as phones do, without focus, when it becomes a phone', () => {
    expect(rotate('tablet', 'phone').component.show).toHaveBeenCalledWith(false);
  });

  test('drops the phone backdrop and position when it stops being a phone', () => {
    const { component, $el } = rotate('phone', 'tablet');

    expect(component.hideBackdrop).toHaveBeenCalled();
    expect($el[0].style.top).toBe('');
  });
});

describe('a full-screen composer whose screen crosses the short threshold', () => {
  // Its controls depend on it, though its position doesn't change.
  test.each([
    [false, true],
    [true, false],
  ])('redraws when short goes from %s to %s', (before, after) => {
    const { state, component } = composer();
    jest.spyOn(app, 'screen').mockReturnValue('tablet');
    const short = jest.spyOn(state, 'isShortScreen').mockReturnValue(before);
    (state.screenChanged as jest.Mock).mockImplementation(() => short.mockReturnValue(after));
    const redraw = jest.spyOn(m, 'redraw').mockImplementation(() => {});
    state.position = ComposerState.Position.FULLSCREEN;
    component.wasPhone = false;

    component.screenChanged();

    expect(state.position).toBe(ComposerState.Position.FULLSCREEN);
    expect(redraw).toHaveBeenCalled();
  });
});

describe('the phone backdrop', () => {
  // Rotating to a phone shows the composer again; a second backdrop would outlive the composer.
  test('is never shown twice', () => {
    const { component } = composer();

    component.showBackdrop();
    component.showBackdrop();
    expect(document.querySelectorAll('.composer-backdrop')).toHaveLength(1);

    component.hideBackdrop();
    expect(document.querySelectorAll('.composer-backdrop')).toHaveLength(0);
  });
});
