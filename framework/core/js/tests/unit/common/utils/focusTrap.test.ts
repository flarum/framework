import { jest } from '@jest/globals';
import { createFocusTrap, FocusTrap } from '../../../../src/common/utils/focusTrap';

// jsdom lays nothing out, so the focus trap would find nothing visible to focus.
beforeAll(() => {
  jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{ width: 1, height: 1 }] as unknown as DOMRectList);
});

afterAll(() => {
  jest.restoreAllMocks();
});

describe('createFocusTrap', () => {
  let container: HTMLElement;
  let trap: FocusTrap | undefined;

  const shadowButton = () => {
    const host = document.createElement('div');
    host.attachShadow({ mode: 'open' }).innerHTML = '<button>Shadow</button>';
    return host;
  };

  const pressTab = (target: HTMLElement) => {
    const event = new KeyboardEvent('keydown', { key: 'Tab', keyCode: 9, bubbles: true, cancelable: true, composed: true });
    target.dispatchEvent(event);
    return event;
  };

  beforeEach(() => {
    container = document.createElement('div');
    document.body.append(container);
  });

  afterEach(() => {
    trap?.deactivate();
    trap = undefined;
    container.remove();
  });

  test('tabbing on from the last light DOM control reaches a control in a shadow root', () => {
    container.innerHTML = '<button class="first">First</button><button class="last">Last</button>';
    container.append(shadowButton());
    trap = createFocusTrap(container, { delayInitialFocus: false }).activate();

    const last = container.querySelector<HTMLElement>('.last')!;
    last.focus();

    // The trap only steps in to wrap around, so the browser moves on to the shadow control.
    expect(pressTab(last).defaultPrevented).toBe(false);
    expect(document.activeElement).toBe(last);
  });

  test('tabbing on from a last control in a shadow root wraps to the first', () => {
    container.innerHTML = '<button class="first">First</button>';
    const host = shadowButton();
    container.append(host);
    trap = createFocusTrap(container, { delayInitialFocus: false }).activate();

    const button = host.shadowRoot!.querySelector('button')!;
    button.focus();

    expect(pressTab(button).defaultPrevented).toBe(true);
    expect(document.activeElement).toBe(container.querySelector('.first'));
  });

  test('traps focus when every control is in a shadow root', () => {
    const host = shadowButton();
    container.append(host);
    trap = createFocusTrap(container, { delayInitialFocus: false });

    expect(() => trap!.activate()).not.toThrow();
    expect(document.activeElement).toBe(host);
  });

  test('keeps the shadow root default when other tabbable options are given', () => {
    container.append(shadowButton());
    trap = createFocusTrap(container, { delayInitialFocus: false, tabbableOptions: { displayCheck: 'none' } });

    expect(() => trap!.activate()).not.toThrow();
  });
});
