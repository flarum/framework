import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import { jest } from '@jest/globals';
import Composer from '../../../../src/forum/components/Composer';
import ComposerState from '../../../../src/forum/states/ComposerState';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

let component: any;

// A composer wired up as `oncreate` does, with a handle, but no layout.
const composer = () => {
  const state = new ComposerState();
  state.position = ComposerState.Position.NORMAL;
  component = Object.create(Composer.prototype);
  component.attrs = { state };
  component.state = state;

  const $el = $('<div></div>');
  jest.spyOn($el, 'height').mockReturnValue(300);
  component.$ = () => $el;
  for (const method of ['changeHeight', 'updateBodyPadding', 'initializeHeight', 'onresize']) jest.spyOn(component, method).mockImplementation(() => {});
  jest.spyOn(state, 'computedHeight').mockReturnValue(300);

  component.oncreate({ dom: $el[0], attrs: component.attrs });
  const handle = document.createElement('div');
  component.configHandle({ dom: handle });

  return { component, handle };
};

const pointer = (target: EventTarget, type: string, clientY: number, pointerId = 1, extra = {}) =>
  $(target).trigger($.Event(type, { clientY, pointerId, button: 0, buttons: type === 'pointerup' ? 0 : 1, ...extra }));

afterEach(() => {
  component.onremove({});
  jest.restoreAllMocks();
});

// Touch screens send pointer events, not mouse events, for a drag.
describe('dragging the composer handle', () => {
  test('resizes the composer', () => {
    const { component, handle } = composer();

    pointer(handle, 'pointerdown', 500);
    pointer(document, 'pointermove', 450);

    expect(component.changeHeight).toHaveBeenLastCalledWith(350);
  });

  test.each(['pointerup', 'pointercancel'])('stops resizing on %s', (end) => {
    const { component, handle } = composer();

    pointer(handle, 'pointerdown', 500);
    pointer(document, 'pointermove', 450);
    pointer(document, end, 450);
    pointer(document, 'pointermove', 400);

    expect(component.changeHeight).toHaveBeenCalledTimes(1);
  });

  // A second finger, or a palm resting on the screen.
  test('ignores other pointers', () => {
    const { component, handle } = composer();

    pointer(handle, 'pointerdown', 500, 1);
    pointer(document, 'pointermove', 100, 2);
    pointer(document, 'pointerup', 100, 2);
    pointer(document, 'pointermove', 450, 1);

    expect(component.changeHeight).toHaveBeenCalledTimes(1);
    expect(component.changeHeight).toHaveBeenLastCalledWith(350);
  });

  test('stops when the primary mouse button is released while another is held', () => {
    const { component, handle } = composer();

    pointer(handle, 'pointerdown', 500);
    pointer(document, 'pointermove', 450, 1, { buttons: 2 });
    // Pressing the primary button again while the other is held sends no `pointerdown`.
    pointer(document, 'pointermove', 400, 1, { buttons: 3 });

    expect(component.changeHeight).not.toHaveBeenCalled();
  });

  test('ignores a press with another mouse button', () => {
    const { component, handle } = composer();

    pointer(handle, 'pointerdown', 500, 1, { button: 2 });
    pointer(document, 'pointermove', 450);

    expect(component.changeHeight).not.toHaveBeenCalled();
  });

  test('stops when the composer leaves its docked position', () => {
    const { component, handle } = composer();
    jest.spyOn(component, 'focus').mockImplementation(() => {});
    jest.spyOn(component, 'updateHeight').mockImplementation(() => {});

    pointer(handle, 'pointerdown', 500);
    component.prevPosition = ComposerState.Position.NORMAL;
    component.state.position = ComposerState.Position.FULLSCREEN;
    component.animatePositionChange();
    pointer(document, 'pointermove', 450);

    expect(component.changeHeight).not.toHaveBeenCalled();
  });

  // A drag that lost its end event mustn't block the next one.
  test('starts again from a new press on the handle', () => {
    const { component, handle } = composer();

    pointer(handle, 'pointerdown', 500, 1);
    pointer(handle, 'pointerdown', 500, 2);
    pointer(document, 'pointermove', 450, 2);

    expect(component.changeHeight).toHaveBeenLastCalledWith(350);
  });

  test('keeps the editor focused and the page unselected while pressing the handle', () => {
    const { handle } = composer();

    for (const type of ['pointerdown', 'mousedown', 'dragstart']) {
      const event = $.Event(type, { clientY: 500, pointerId: 1, button: 0 });
      $(handle).trigger(event);
      expect(event.isDefaultPrevented()).toBe(true);
    }
  });
});

describe('extensions driving the drag', () => {
  // An extension may still call these with mouse events, or with none.
  test('resize with a plain mouse event and stop without an event', () => {
    const { component } = composer();
    component.handle = $('<div></div>');
    component.mouseStart = 500;
    component.heightStart = 300;

    component.onmousemove($.Event('mousemove', { clientY: 450 }));
    component.onmousemove(new MouseEvent('mousemove', { clientY: 440 }));
    component.onmouseup();
    component.onmousemove($.Event('mousemove', { clientY: 400 }));

    expect(component.changeHeight).toHaveBeenCalledTimes(2);
    expect(component.changeHeight).toHaveBeenLastCalledWith(360);
  });
});
