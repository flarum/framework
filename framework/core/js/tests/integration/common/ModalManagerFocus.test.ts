import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import { app } from '../../../src/forum';
import ModalManager from '../../../src/common/components/ModalManager';
import Modal, { type IInternalModalAttrs } from '../../../src/common/components/Modal';
import ModalManagerState from '../../../src/common/states/ModalManagerState';
import type Mithril from 'mithril';

beforeAll(() => {
  bootstrapForum();
  app.boot();

  // jsdom lays nothing out, so the focus trap would find nothing visible to focus.
  jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{ width: 1, height: 1 }] as unknown as DOMRectList);
});

const frame = () => new Promise((resolve) => requestAnimationFrame(resolve));
const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

const open = async (modal: Parameters<ModalManagerState['show']>[0]) => {
  await app.modal.show(modal);
  await frame();
  m.redraw.sync();
  await frame();
  await tick();
};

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
    await open(AutofocusModal);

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

  describe('while the dialog slides in', () => {
    let slideEnds: () => void;
    let slideIsCancelled: () => void;
    const scrollIntoView = jest.fn();
    const focus = jest.spyOn(HTMLElement.prototype, 'focus');

    beforeEach(() => {
      const finished = new Promise<void>((resolve, reject) => {
        slideEnds = resolve;
        slideIsCancelled = reject;
      });
      Element.prototype.getAnimations = () => [{ finished }] as unknown as Animation[];
      Element.prototype.scrollIntoView = scrollIntoView;
      scrollIntoView.mockClear();
      focus.mockClear();
    });

    afterEach(() => {
      delete (Element.prototype as any).getAnimations;
      delete (Element.prototype as any).scrollIntoView;
    });

    test.each([
      ['the first control', () => PlainModal, '.Modal-close button'],
      ['the control marked with data-autofocus', () => AutofocusModal, '.second'],
    ])('focuses %s without scrolling to it until the dialog is in place', async (_, modal, selector) => {
      await open(modal());

      const control = document.querySelector(selector);
      expect(document.activeElement).toBe(control);
      expect(focus.mock.calls.filter((_, i) => focus.mock.contexts[i] === control)).toEqual([[{ preventScroll: true }]]);
      expect(scrollIntoView).not.toHaveBeenCalled();

      slideEnds();
      await tick();

      expect(scrollIntoView.mock.contexts).toEqual([control]);
      expect(scrollIntoView).toHaveBeenCalledWith({ block: 'nearest' });
    });

    test('does not scroll back to a control that focus has left', async () => {
      await open(PlainModal);
      document.querySelector<HTMLElement>('.last')!.focus();

      slideEnds();
      await tick();

      expect(scrollIntoView).not.toHaveBeenCalled();
    });

    test('does not scroll a dialog that closes before it is in place', async () => {
      await open(PlainModal);

      slideIsCancelled();
      await tick();

      expect(scrollIntoView).not.toHaveBeenCalled();
    });

    test('selects the text of a field marked with data-autofocus', async () => {
      await open(AutofocusFieldModal);

      const field = document.querySelector<HTMLInputElement>('.field')!;
      expect(document.activeElement).toBe(field);
      expect([field.selectionStart, field.selectionEnd]).toEqual([0, 7]);
    });

    test('leaves focus on a control the modal focused itself', async () => {
      await open(SelfFocusingModal);

      expect(document.activeElement?.classList.contains('last')).toBe(true);
    });

    test('scrolls to the control Tab wraps around to', async () => {
      await open(PlainModal);
      document.querySelector<HTMLElement>('.last')!.focus();
      focus.mockClear();

      document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true }));

      expect(document.activeElement).toBe(document.querySelector('.Modal-close button'));
      expect(focus.mock.calls).toEqual([[{ preventScroll: false }]]);
    });
  });
});

class PlainModal extends Modal {
  className() {
    return 'PlainModal';
  }

  title() {
    return 'Title';
  }

  content() {
    return m('button.last', 'Last');
  }
}

class SelfFocusingModal extends PlainModal {
  oncreate(vnode: Mithril.VnodeDOM<IInternalModalAttrs, this>) {
    super.oncreate(vnode);
    this.element.querySelector<HTMLElement>('.last')!.focus();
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

class AutofocusFieldModal extends PlainModal {
  content() {
    return m('input.field', { 'data-autofocus': true, value: 'Prefill' });
  }
}
