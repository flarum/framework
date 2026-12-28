import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { createFocusTrap, type FocusTrap } from '../../../../src/common/utils/focusTrap';

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('focus trap', () => {
  let container: HTMLElement;
  let opener: HTMLButtonElement;
  let outside: HTMLInputElement;
  let trap: FocusTrap;

  beforeAll(() => {
    bootstrapForum();

    // jsdom lays nothing out, so the focus trap would find nothing visible to focus.
    jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{ width: 1, height: 1 }] as unknown as DOMRectList);
  });

  beforeEach(() => {
    container = document.createElement('div');
    opener = document.createElement('button');
    outside = document.createElement('input');
    document.body.replaceChildren(container, opener, outside);
    opener.focus();
  });

  afterEach(() => trap.deactivate({ returnFocus: false }));

  const activate = async (options = {}) => {
    trap = createFocusTrap(container, { fallbackFocus: container, ...options });
    trap.activate();
    await tick();
  };

  const button = (id: string) => {
    const element = document.createElement('button');
    element.id = id;
    return element;
  };

  const shadow = (...children: Element[]) => {
    const host = document.createElement('div');
    host.attachShadow({ mode: 'open' }).append(...children);
    return host;
  };

  const focusedId = () => {
    let element = document.activeElement;
    while (element?.shadowRoot?.activeElement) element = element.shadowRoot.activeElement;
    return element?.id || element?.tagName;
  };

  describe('when the focused control is removed', () => {
    test('focuses the control after it, without scrolling', async () => {
      const [close, link, last] = ['close', 'link', 'last'].map(button);
      container.append(close, link, last);
      await activate();
      link.focus();

      const focus = jest.spyOn(HTMLElement.prototype, 'focus');
      link.remove();
      await tick();

      expect(focusedId()).toBe('last');
      expect(focus.mock.calls).toEqual([[{ preventScroll: true }]]);
      focus.mockRestore();
    });

    test('focuses the control before it if it was the last one', async () => {
      const [close, link, last] = ['close', 'link', 'last'].map(button);
      container.append(close, link, last);
      await activate();
      last.focus();
      last.remove();
      await tick();

      expect(focusedId()).toBe('link');
    });

    test('notices it after focus moved within one shadow root', async () => {
      const [first, second] = ['first', 'second'].map(button);
      container.append(button('close'), shadow(first, second));
      await activate();
      first.focus();
      second.focus();
      second.remove();
      await tick();

      expect(focusedId()).toBe('first');
    });

    test.each(['light', 'shadow'])('keeps focus in the trap if it moves outside in the same turn (%s)', async (kind) => {
      const inner = button('inner');
      container.append(button('close'), kind === 'light' ? inner : shadow(inner));
      await activate();
      inner.focus();
      inner.remove();
      opener.focus();

      expect(focusedId()).toBe('close');
      await tick();
      expect(focusedId()).toBe('close');
    });

    test.each(['light', 'shadow'])('leaves focus alone if the control had already lost it (%s)', async (kind) => {
      const inner = button('inner');
      container.append(button('close'), kind === 'light' ? inner : shadow(inner));
      await activate();
      inner.focus();
      inner.blur();
      await tick();
      inner.remove();
      await tick();

      expect(focusedId()).toBe('BODY');

      opener.focus();
      expect(focusedId()).toBe('close');
    });

    test('does not go back to the start when it is only moved', async () => {
      const [close, link] = ['close', 'link'].map(button);
      container.append(close, link);
      await activate();
      link.focus();
      container.append(link);
      await tick();

      expect(focusedId()).not.toBe('close');
    });
  });

  test('keeps focus in the trap when the focused control is disabled', async () => {
    const inner = button('inner') as HTMLButtonElement;
    container.append(button('close'), inner);
    await activate();
    inner.focus();
    inner.disabled = true;
    opener.focus();

    expect(focusedId()).toBe('close');
  });

  test.each(['light', 'shadow'])('goes back to a control that had focus before the trap started (%s)', async (kind) => {
    const inner = button('inner');
    container.append(button('close'), kind === 'light' ? inner : shadow(inner));
    inner.focus();
    await activate();
    expect(focusedId()).toBe('inner');

    opener.focus();
    expect(focusedId()).toBe('inner');
  });

  test('goes back to the control focus moved to within one shadow root', async () => {
    const [first, second] = ['first', 'second'].map(button);
    container.append(shadow(first, second));
    await activate();
    first.focus();
    second.focus();
    opener.focus();

    expect(focusedId()).toBe('second');
  });

  test('starts on the initial focus again when it resumes', async () => {
    const [close, link] = ['close', 'link'].map(button);
    container.append(close, link);
    await activate({ initialFocus: link });
    close.focus();
    trap.pause();
    close.remove();
    await tick();
    outside.focus();
    trap.unpause();
    await tick();

    expect(focusedId()).toBe('link');
  });

  describe('when a click outside ends it', () => {
    const clickOutside = async (options = {}) => {
      container.append(button('close'));
      await activate({ clickOutsideDeactivates: true, ...options });
      outside.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
      outside.focus();
      await tick();
    };

    test('leaves focus on the input that was clicked', async () => {
      await clickOutside();
      expect(document.activeElement === outside).toBe(true);
    });

    test('uses the return focus it was given', async () => {
      await clickOutside({ setReturnFocus: opener });
      expect(document.activeElement === opener).toBe(true);
    });
  });

  test('returns focus to the opener', async () => {
    container.append(button('close'));
    await activate();
    trap.deactivate();
    await tick();

    expect(document.activeElement === opener).toBe(true);
  });
});
