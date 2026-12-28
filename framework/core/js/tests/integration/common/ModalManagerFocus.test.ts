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
  jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{ width: 1, height: 1 }] as unknown as DOMRectList);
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

    // Backwards from the first control, the trap wraps to the web component.
    close.focus();
    pressTab(true);
    expect(document.activeElement === host).toBe(true);
    expect(host.shadowRoot!.activeElement).not.toBeNull();

    // And forwards from there, back to the first one.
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
});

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
