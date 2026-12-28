import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import { app } from '../../../src/forum';
import ModalManager from '../../../src/common/components/ModalManager';
import Modal from '../../../src/common/components/Modal';
import ModalManagerState from '../../../src/common/states/ModalManagerState';

beforeAll(() => {
  bootstrapForum();
  app.boot();

  // jsdom lays nothing out, so the focus trap would find nothing visible to focus.
  jest.spyOn(Element.prototype, 'getClientRects').mockImplementation(function (this: Element) {
    return (getComputedStyle(this).display === 'none' ? [] : [{ width: 1, height: 1 }]) as unknown as DOMRectList;
  });
});

const frame = () => new Promise((resolve) => requestAnimationFrame(resolve));
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('focus in a modal', () => {
  let root: HTMLElement;
  let opener: HTMLButtonElement;
  let manager: ModalManager;

  beforeEach(() => {
    app.modal = new ModalManagerState();
    root = document.createElement('div');
    opener = document.createElement('button');
    document.body.append(root, opener);
    m.mount(root, { view: () => m(ModalManager, { state: app.modal, oncreate: (vnode: any) => (manager = vnode.state) }) });
    opener.focus();
  });

  afterEach(() => {
    app.modal.close();
    m.redraw.sync();
    m.mount(root, null);
    root.remove();
    opener.remove();
  });

  test('starts on the element the modal marks with data-autofocus, and returns to the opener', async () => {
    await app.modal.show(AutofocusModal);
    await frame();
    m.redraw.sync();
    await frame();
    await tick();

    expect(document.activeElement?.classList.contains('second')).toBe(true);

    app.modal.close();
    m.redraw.sync();
    await frame();
    await tick();

    expect(document.activeElement).toBe(opener);
  });

  test('a redraw that lands before the dialog is drawn does not leave it untrapped', async () => {
    const modal = { componentClass: AutofocusModal as any, attrs: {}, key: 99 };
    app.modal.modal = modal;
    app.modal.modalList = [modal];

    // The modal is in the state but not drawn yet.
    (manager as any).onupdate({});
    await frame();

    m.redraw.sync();
    await frame();
    await tick();

    expect(document.activeElement?.classList.contains('second')).toBe(true);
  });

  const open = async (modal: any) => {
    await app.modal.show(modal);
    await frame();
    m.redraw.sync();
    await frame();
    await tick();
  };

  const pressTab = (shiftKey = false) => {
    const active = document.activeElement!;
    const event = new KeyboardEvent('keydown', { key: 'Tab', shiftKey, bubbles: true, cancelable: true, composed: true });
    (active.shadowRoot?.activeElement ?? active).dispatchEvent(event);

    return event;
  };

  test('includes a control inside a web component in the tab order', async () => {
    await open(WebComponentModal);

    const host = document.querySelector('.WebComponentModal test-button')!;
    const close = document.querySelector<HTMLElement>('.WebComponentModal .Modal-close button')!;

    // The browser moves focus on to the web component; the trap must not wrap yet.
    document.querySelector<HTMLElement>('.WebComponentModal .light')!.focus();
    expect(pressTab().defaultPrevented).toBe(false);

    close.focus();
    pressTab(true);
    expect(document.activeElement === host).toBe(true);
    expect(host.shadowRoot!.activeElement).not.toBeNull();

    pressTab();
    expect(document.activeElement === close).toBe(true);
  });

  test('traps focus when every control is inside a web component', async () => {
    await open(OnlyWebComponentModal);

    expect(document.activeElement === document.querySelector('.OnlyWebComponentModal test-button')).toBe(true);

    opener.focus();
    expect(document.activeElement === document.querySelector('.OnlyWebComponentModal test-button')).toBe(true);
  });

  test('lets a web component added after the modal opened take focus', async () => {
    await open(AutofocusModal);

    const host = document.createElement('test-button');
    document.querySelector('.AutofocusModal .Modal-content')!.append(host);
    host.shadowRoot!.querySelector('button')!.focus();

    expect(document.activeElement === host).toBe(true);

    opener.focus();
    expect(document.activeElement === host).toBe(true);
  });

  test('skips a hidden control in a nested web component when wrapping', async () => {
    await open(AutofocusModal);

    const outer = document.createElement('test-button');
    const inner = document.createElement('test-button');
    outer.shadowRoot!.replaceChildren(inner);
    inner.shadowRoot!.querySelector('button')!.style.display = 'none';
    document.querySelector('.AutofocusModal .Modal-content')!.append(outer);

    document.querySelector<HTMLElement>('.AutofocusModal .Modal-close button')!.focus();
    pressTab(true);

    expect(document.activeElement?.classList.contains('second')).toBe(true);
  });

  test('lets a control inside a web component that is not a tab stop take focus', async () => {
    await open(AutofocusModal);

    const host = document.createElement('test-button');
    host.shadowRoot!.querySelector('button')!.tabIndex = -1;
    document.querySelector('.AutofocusModal .Modal-content')!.append(host);
    host.shadowRoot!.querySelector('button')!.focus();

    expect(document.activeElement === host).toBe(true);
  });

  test.each(['the control', 'the web component'])('moves focus to the dialog when %s with focus is removed', async (removed) => {
    await open(OnlyWebComponentModal);

    const dialog = document.querySelector('.OnlyWebComponentModal')!;
    const host = dialog.querySelector('test-button')!;
    expect(document.activeElement === host).toBe(true);

    (removed === 'the control' ? host.shadowRoot!.querySelector('button')! : host).remove();
    await tick();
    expect(document.activeElement === dialog).toBe(true);

    opener.focus();
    expect(document.activeElement === dialog).toBe(true);
  });

  test('moves focus to a control that is left when a slotted one with focus is removed', async () => {
    await open(AutofocusModal);

    const host = document.createElement('test-button');
    const slotted = document.createElement('button');
    host.shadowRoot!.replaceChildren(document.createElement('slot'));
    host.append(slotted);
    document.querySelector('.AutofocusModal .Modal-content')!.append(host);

    slotted.focus();
    slotted.remove();
    await tick();
    expect(document.activeElement?.classList.contains('second')).toBe(true);
  });

  test('moves focus to the dialog when its only control, outside a web component, is removed', async () => {
    controlReady = false;
    await open(LateWebComponentModal);

    const dialog = document.querySelector('.LateWebComponentModal')!;
    const button = document.createElement('button');
    dialog.querySelector('.Modal-content')!.append(button);
    button.focus();
    button.remove();
    await tick();

    expect(document.activeElement === dialog).toBe(true);
  });

  test('moves focus to the dialog on Tab when its last tab stop goes away', async () => {
    await open(OnlyWebComponentModal);

    const dialog = document.querySelector('.OnlyWebComponentModal')!;
    dialog.querySelector('test-button')!.shadowRoot!.querySelector('button')!.tabIndex = -1;

    expect(pressTab().defaultPrevented).toBe(true);
    expect(document.activeElement === dialog).toBe(true);
  });

  test('pulls focus back to a late control with a positive tabindex', async () => {
    await open(AutofocusModal);

    const host = document.createElement('test-button');
    host.shadowRoot!.querySelector('button')!.tabIndex = 1;
    document.querySelector('.AutofocusModal .Modal-content')!.append(host);
    host.shadowRoot!.querySelector('button')!.focus();

    const errors: unknown[] = [];
    const onError = (e: ErrorEvent) => {
      errors.push(e.error);
      e.preventDefault();
    };
    window.addEventListener('error', onError);
    opener.focus();
    window.removeEventListener('error', onError);

    expect(errors).toHaveLength(0);
    expect(document.querySelector('.AutofocusModal')!.contains(document.activeElement)).toBe(true);
  });

  describe('that opens without any controls', () => {
    let dialog: HTMLElement;

    beforeEach(async () => {
      controlReady = false;
      await open(LateWebComponentModal);
      dialog = document.querySelector('.LateWebComponentModal')!;
    });

    test('is trapped on the dialog', () => {
      expect(document.activeElement === dialog).toBe(true);

      opener.focus();
      expect(document.activeElement === dialog).toBe(true);
    });

    test('lets Tab reach a control that appears without a redraw', () => {
      const host = document.createElement('test-button');
      dialog.querySelector('.Modal-content')!.append(host);
      pressTab();

      expect(document.activeElement === host).toBe(true);
    });

    test('gives a control that appears with a redraw the initial focus', async () => {
      controlReady = true;
      m.redraw.sync();
      await frame();
      await tick();

      const host = dialog.querySelector('test-button');
      expect(host).not.toBeNull();
      expect(document.activeElement === host).toBe(true);
    });

    test('waits for the element marked with data-autofocus to be enabled', async () => {
      const marked = document.createElement('button');
      marked.dataset.autofocus = 'true';
      marked.disabled = true;
      dialog.querySelector('.Modal-content')!.append(document.createElement('button'), marked);
      m.redraw.sync();
      await frame();
      expect(document.activeElement === dialog).toBe(true);

      marked.disabled = false;
      m.redraw.sync();
      await frame();
      expect(document.activeElement === marked).toBe(true);
    });
  });
});

let controlReady = false;

customElements.define(
  'test-button',
  class extends HTMLElement {
    constructor() {
      super();
      this.attachShadow({ mode: 'open' }).append(document.createElement('button'));
    }
  }
);

class WebComponentModal extends Modal {
  className() {
    return 'WebComponentModal';
  }

  title() {
    return 'Title';
  }

  content() {
    return m('div', [m('button.light', 'Light'), m('test-button')]);
  }
}

class OnlyWebComponentModal extends WebComponentModal {
  protected static readonly isDismissibleViaCloseButton: boolean = false;

  className() {
    return 'OnlyWebComponentModal';
  }

  content() {
    return m('test-button');
  }
}

class LateWebComponentModal extends OnlyWebComponentModal {
  className() {
    return 'LateWebComponentModal';
  }

  content() {
    return controlReady ? m('test-button') : m('p', 'Loading');
  }
}

class AutofocusModal extends Modal {
  className() {
    return 'AutofocusModal';
  }

  title() {
    return 'Title';
  }

  content() {
    return m('div', [m('button.first', 'First'), m('button.second', { 'data-autofocus': true }, 'Second')]);
  }
}
