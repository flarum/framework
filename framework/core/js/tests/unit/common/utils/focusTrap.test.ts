import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import mockLayout from '@flarum/jest-config/src/mockLayout';
import { createFocusTrap, firstTabbable, type FocusTrap } from '../../../../src/common/utils/focusTrap';

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('focus trap', () => {
  let container: HTMLElement;
  let opener: HTMLButtonElement;
  let trap: FocusTrap | undefined;

  beforeAll(() => {
    bootstrapForum();
    mockLayout();
  });

  beforeEach(() => {
    container = document.createElement('div');
    opener = document.createElement('button');
    opener.id = 'opener';
    document.body.replaceChildren(container, opener);
    opener.focus();
  });

  afterEach(() => {
    trap?.deactivate({ returnFocus: false });
    trap = undefined;
  });

  const activate = async (options = {}) => {
    trap = createFocusTrap(container, options);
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

  describe('initial focus', () => {
    // A host that can take focus itself, without passing it on.
    const focusableHost = (...children: Element[]) => {
      const host = shadow(...children);
      host.id = 'host';
      host.tabIndex = 0;
      return host;
    };

    test('stays on a control in a shadow root that already has it', async () => {
      const inner = button('inner');
      container.append(button('close'), focusableHost(inner));
      inner.focus();
      await activate();

      expect(focusedId()).toBe('inner');
    });

    test('stays on a control in a shadow root that gets it before the trap sets it', async () => {
      const inner = button('inner');
      container.append(button('close'), focusableHost(inner));
      trap = createFocusTrap(container);
      trap.activate();
      inner.focus();
      await tick();
      expect(focusedId()).toBe('inner');

      opener.focus();
      expect(focusedId()).toBe('inner');
    });

    test('goes to the target it was given all the same', async () => {
      const [inner, close] = ['inner', 'close'].map(button);
      container.append(focusableHost(inner), close);
      inner.focus();
      await activate({ initialFocus: close });

      expect(focusedId()).toBe('close');
    });

    test('goes to the first control if focus is outside', async () => {
      container.append(shadow(button('inner')), button('close'));
      await activate();

      expect(focusedId()).toBe('inner');
    });
  });

  test('returns focus to a control in the trap below', async () => {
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

  test('works inside a shadow root', async () => {
    const [close, link] = ['close', 'link'].map(button);
    container.append(close, link);
    document.body.append(shadow(container));
    link.focus();
    await activate();
    expect(focusedId()).toBe('link');
  });

  test('works in another document', async () => {
    const frame = document.body.appendChild(document.createElement('iframe'));
    const doc = frame.contentDocument!;
    jest.spyOn((frame.contentWindow as any).Element.prototype, 'getClientRects').mockReturnValue([{ width: 1, height: 1 }]);
    doc.body.innerHTML = '<button id="before"></button><div id="trap"><button id="one"></button><button id="two"></button></div>';

    doc.getElementById('two')!.focus();
    trap = createFocusTrap('#trap', { document: doc });
    trap.activate();
    await tick();
    expect(doc.activeElement?.id).toBe('two');

    doc.getElementById('before')!.focus();
    expect(doc.activeElement?.id).toBe('one');
  });

  test('a click outside does not return focus if it is told not to', async () => {
    container.append(button('close'));
    await activate({ clickOutsideDeactivates: true, returnFocusOnDeactivate: false });
    document.body.dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
    await tick();

    expect(trap!.active).toBe(false);
    expect(focusedId()).toBe('close');
  });

  // The library throws while it brings focus back. These start to fail, and can
  // become normal tests, once a version that no longer does is installed.
  describe('keeps focus from leaving a control with a positive tabindex in a shadow root', () => {
    const leave = async (add: 'before' | 'after', hostTabIndex?: number) => {
      const inner = button('inner');
      inner.tabIndex = 1;
      const host = shadow(inner);
      if (hostTabIndex !== undefined) host.tabIndex = hostTabIndex;

      container.append(button('close'));
      if (add === 'before') container.append(host);
      await activate();
      if (add === 'after') container.append(host);
      inner.focus();

      const onError = (e: ErrorEvent) => e.preventDefault();
      window.addEventListener('error', onError);
      opener.focus();
      window.removeEventListener('error', onError);
    };

    test.failing('when the host is not a tab stop', async () => {
      await leave('before', -1);
      expect(focusedId()).not.toBe('opener');
    });

    test.failing('when it was added after the trap started', async () => {
      await leave('after');
      expect(focusedId()).not.toBe('opener');
    });
  });

  test('firstTabbable finds a control in a shadow root', () => {
    const inner = button('inner');
    container.append(shadow(inner));

    expect(firstTabbable(container) === inner).toBe(true);
  });
});
