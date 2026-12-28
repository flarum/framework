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

    test('focuses it again when it is only moved', async () => {
      const [close, link] = ['close', 'link'].map(button);
      container.append(close, link);
      await activate();
      link.focus();
      container.prepend(link);
      await tick();

      expect(focusedId()).toBe('link');
    });

    test('focuses the control next to it when it is moved out of the trap', async () => {
      const [close, link, last] = ['close', 'link', 'last'].map(button);
      container.append(close, link, last);
      await activate();
      link.focus();
      document.body.append(link);
      await tick();

      expect(focusedId()).toBe('last');
    });

    test('follows the tab order', async () => {
      const [first, second, third] = ['first', 'second', 'third'].map(button);
      second.tabIndex = 2;
      third.tabIndex = 1;
      container.append(first, second, third);
      await activate();
      second.focus();
      second.remove();
      await tick();

      expect(focusedId()).toBe('first');
    });

    test('knows controls that were added after the trap started', async () => {
      const [close, late, last] = ['close', 'late', 'last'].map(button);
      container.append(close);
      await activate();
      container.append(late, last);
      late.focus();
      late.remove();
      await tick();

      expect(focusedId()).toBe('last');
    });

    test.each(['none', 'legacy-full'] as const)('keeps focus in the trap with displayCheck %s', async (displayCheck) => {
      const inner = button('inner');
      container.append(button('close'), inner);
      await activate({ tabbableOptions: { displayCheck } });
      inner.focus();
      inner.remove();
      opener.focus();

      expect(focusedId()).toBe('close');
    });
  });

  test('does not look through the container again on every focus change', async () => {
    const buttons = ['a', 'b', 'c'].map(button);
    container.append(...buttons);
    await activate();
    buttons[1].focus();

    const checks = jest.mocked(Element.prototype.getClientRects);
    checks.mockClear();
    buttons[2].focus();
    buttons[0].focus();

    expect(checks).not.toHaveBeenCalled();
  });

  test('returns focus to the opener in a trap below', async () => {
    const [title, logIn] = ['title', 'logIn'].map(button);
    container.append(title, logIn);
    await activate({ clickOutsideDeactivates: true });
    logIn.focus();

    const dialog = document.createElement('div');
    dialog.append(button('close'));
    document.body.append(dialog);
    const upper = createFocusTrap(dialog);
    upper.activate();
    await tick();
    expect(focusedId()).toBe('close');

    upper.deactivate();
    await tick();
    await tick();
    expect(focusedId()).toBe('logIn');
  });

  test('returns focus from a trap inside a shadow root', async () => {
    container.append(button('close'));
    document.body.append(shadow(container));
    await activate();
    expect(focusedId()).toBe('close');

    trap.deactivate();
    await tick();
    expect(focusedId()).toBe(opener.tagName);
  });

  test('works in another document', async () => {
    const frame = document.body.appendChild(document.createElement('iframe'));
    const doc = frame.contentDocument!;
    jest.spyOn((frame.contentWindow as any).Element.prototype, 'getClientRects').mockReturnValue([{ width: 1, height: 1 }]);
    doc.body.innerHTML = '<button id="before"></button><div id="trap"><button id="one"></button><button id="two"></button></div>';
    const active = () => doc.activeElement?.id;

    doc.getElementById('before')!.focus();
    trap = createFocusTrap('#trap', { document: doc });
    trap.activate();
    await tick();
    expect(active()).toBe('one');

    doc.getElementById('two')!.focus();
    doc.getElementById('two')!.remove();
    await tick();
    expect(active()).toBe('one');

    trap.deactivate();
    await tick();
    expect(active()).toBe('before');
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
