import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import { app } from '../../../src/forum';
import mq from 'mithril-query';
import m from 'mithril';
import ModalManager from '../../../src/common/components/ModalManager';
import Modal, { type IInternalModalAttrs } from '../../../src/common/components/Modal';
import ModalManagerState from '../../../src/common/states/ModalManagerState';
import AlertManager from '../../../src/common/components/AlertManager';

beforeAll(() => bootstrapForum());

// Lets the rejection handlers run, and Node report a rejection nothing handled.
const flushPromises = () => new Promise((resolve) => setTimeout(resolve));

describe('ModalManager', () => {
  beforeAll(() => app.boot());

  afterEach(() => {
    jest.restoreAllMocks();
    app.alerts.clear();
  });

  test('a failed lazy modal removes the loading backdrop and shows an error', async () => {
    const state = new ModalManagerState();
    const manager = mq(ModalManager, { state });
    app.alerts.clear();
    const alerts = mq(AlertManager, { state: app.alerts });
    jest.spyOn(console, 'error').mockImplementation(() => {});
    const error = new Error('ChunkLoadError');
    let rejectImport!: (reason: Error) => void;
    const pending = state.show(
      () =>
        new Promise((resolve, reject) => {
          rejectImport = reject;
        })
    );

    manager.redraw();
    expect(manager).toHaveElement('.Modal-backdrop .LoadingIndicator');

    const rejection = expect(pending).rejects.toBe(error);
    rejectImport(error);
    await rejection;
    manager.redraw();
    alerts.redraw();

    expect(manager).not.toHaveElement('.Modal-backdrop');
    expect(manager).not.toHaveElement('.Modal');
    expect(alerts).toHaveElement('.Alert--error');
    expect(alerts).toContainRaw('Oops! Something went wrong. Please reload the page and try again.');

    await state.show(MyModal);
    manager.redraw();
    expect(manager).toContainRaw('Hello, world!');
    state.close();
  });

  test('a failed lazy modal nobody waits for is logged and shown in an alert', async () => {
    const state = new ModalManagerState();
    const alerts = mq(AlertManager, { state: app.alerts });
    const consoleError = jest.spyOn(console, 'error').mockImplementation(() => {});
    const error = new Error('ChunkLoadError');

    state.show(() => Promise.reject(error));
    await flushPromises();
    alerts.redraw();

    expect(alerts).toHaveElement('.Alert--error');
    expect(consoleError).toHaveBeenCalledTimes(1);
    expect(consoleError).toHaveBeenCalledWith(error);
  });

  test.each([undefined, null])('a missing modal class (%p) rejects and is logged once', async (componentClass) => {
    const state = new ModalManagerState();
    const consoleError = jest.spyOn(console, 'error').mockImplementation(() => {});

    const error = await state.show(componentClass as never).catch((rejection) => rejection);

    expect(error).toBeInstanceOf(Error);
    expect(error).not.toBeInstanceOf(TypeError);
    expect(consoleError).toHaveBeenCalledTimes(1);
    expect(consoleError).toHaveBeenCalledWith(error);
  });

  test('an unexpected error while opening a modal nobody waits for is logged once', async () => {
    const state = new ModalManagerState();
    const error = new Error('opening failed');
    jest.spyOn(m.redraw, 'sync').mockImplementationOnce(() => {
      throw error;
    });
    const consoleError = jest.spyOn(console, 'error').mockImplementation(() => {});

    state.show(MyModal);
    await flushPromises();

    expect(consoleError).toHaveBeenCalledTimes(1);
    expect(consoleError).toHaveBeenCalledWith(error);
  });

  test.each([
    { failure: 'a lazy modal whose chunk fails to load', modal: (error: Error) => () => Promise.reject(error) },
    {
      failure: 'an unexpected error while opening a modal',
      modal: (error: Error) => {
        jest.spyOn(m.redraw, 'sync').mockImplementationOnce(() => {
          throw error;
        });

        return MyModal;
      },
    },
  ])('$failure rejects the caller that waits and is logged once', async ({ modal }) => {
    const state = new ModalManagerState();
    const consoleError = jest.spyOn(console, 'error').mockImplementation(() => {});
    const error = new Error('failed');

    await expect(state.show(modal(error))).rejects.toBe(error);

    expect(consoleError).toHaveBeenCalledTimes(1);
    expect(consoleError).toHaveBeenCalledWith(error);
  });

  describe('modals requested before an earlier one has loaded', () => {
    const lazyModal = () => {
      let load!: () => void;
      const chunk = new Promise((resolve) => {
        load = () => resolve({ default: MyModal });
      });

      return { request: () => chunk, load };
    };

    test('the last one requested stays open', async () => {
      const state = new ModalManagerState();
      const manager = mq(ModalManager, { state });
      const first = lazyModal();

      const shown = state.show(first.request);
      await state.show(MySecondModal);
      first.load();
      await shown;
      manager.redraw();

      expect(manager).toContainRaw('Really cool content');
      expect(manager).not.toContainRaw('Hello, world!');
      state.close();
    });

    test('the last one is not covered by the loading indicator of the one it replaced', async () => {
      const state = new ModalManagerState();
      const manager = mq(ModalManager, { state });

      state.show(lazyModal().request);
      manager.redraw();
      expect(manager).toHaveElement('.LoadingIndicator');

      await state.show(MySecondModal);
      manager.redraw();

      expect(manager).toContainRaw('Really cool content');
      expect(manager).not.toHaveElement('.LoadingIndicator');
      state.close();
    });

    test('closing the last one does not bring up the one it replaced', async () => {
      const state = new ModalManagerState();
      const first = lazyModal();

      const shown = state.show(first.request);
      await state.show(MySecondModal);
      state.close();
      first.load();
      await shown;

      expect(state.isModalOpen()).toBe(false);
    });

    test('a stacked one still opens, on top', async () => {
      const state = new ModalManagerState();
      const stacked = lazyModal();

      const shown = state.show(stacked.request, {}, true);
      await state.show(MySecondModal);
      stacked.load();
      await shown;

      expect(state.modalList.map(({ componentClass }) => componentClass)).toEqual([MySecondModal, MyModal]);
    });

    test('the earlier one opens after one stacked in the meantime', async () => {
      const state = new ModalManagerState();
      const first = lazyModal();

      const shown = state.show(first.request);
      await state.show(MySecondModal, {}, true);
      first.load();
      await shown;

      expect(state.modal?.componentClass).toBe(MyModal);
    });

    test('the earlier one opens when the last one fails to load', async () => {
      jest.spyOn(console, 'error').mockImplementation(() => {});
      const state = new ModalManagerState();
      const first = lazyModal();
      const error = new Error('ChunkLoadError');

      const shown = state.show(first.request);
      await expect(state.show(() => Promise.reject(error))).rejects.toBe(error);
      first.load();
      await shown;

      expect(state.modal?.componentClass).toBe(MyModal);
    });
  });

  test('a modal is named by its title', () => {
    const manager = mq(ModalManager, { state: app.modal });

    app.modal.show(MyModal);

    manager.redraw();

    const labelledBy = manager.find('.ModalManager')[0].getAttribute('aria-labelledby');

    expect(labelledBy).toBeTruthy();
    expect(manager.find(`#${labelledBy}`)[0].textContent).toBe('My Modal');

    app.modal.close();
  });

  describe('the name of a modal', () => {
    let manager: ReturnType<typeof mq>;

    const open = (modal: typeof MyModal) => {
      manager = mq(ModalManager, { state: app.modal });
      app.modal.show(modal);
      manager.redraw();
    };

    const dialog = () => manager.find('.ModalManager')[0];

    const names = () => {
      const id = dialog().getAttribute('aria-labelledby');
      return id === null ? null : Array.from(dialog().querySelectorAll(`[id="${id}"]`), (element) => element.textContent);
    };

    afterEach(() => {
      app.modal.close();
      manager.onremove();
    });

    test('follows a header that is drawn again', () => {
      let draws = 0;

      open(
        class extends MyModal {
          inner() {
            return m('div', { key: draws }, super.inner());
          }
        }
      );

      const heading = dialog().querySelector('h3');
      draws++;
      manager.redraw();

      expect(dialog().querySelector('h3')).not.toBe(heading);
      expect(names()).toEqual(['My Modal']);
    });

    test('appears and goes with the header', () => {
      let loaded = false;

      open(
        class extends MyModal {
          inner() {
            return loaded ? super.inner() : 'Loading';
          }
        }
      );
      expect(names()).toBeNull();

      loaded = true;
      manager.redraw();
      expect(names()).toEqual(['My Modal']);

      loaded = false;
      manager.redraw();
      expect(names()).toBeNull();
    });

    test('can come from another element, and move to a new one', () => {
      let selector = '.first';

      open(
        class extends MyModal {
          content() {
            return [m('p.first', 'First'), m('p.second', { id: 'my-own-id' }, 'Second')];
          }

          labelElement() {
            return this.element.querySelector(selector);
          }
        }
      );
      expect(names()).toEqual(['First']);

      selector = '.second';
      manager.redraw();
      expect(names()).toEqual(['Second']);
      expect(dialog().querySelector('.second')!.id).toBe('my-own-id');

      selector = '.Modal-header h3';
      manager.redraw();
      expect(names()).toEqual(['My Modal']);

      selector = '.first';
      manager.redraw();
      expect(names()).toEqual(['First']);
    });

    test('leaves no generated id behind on an element outside the dialog', () => {
      const outside = document.body.appendChild(document.createElement('p'));
      let useOutside = true;

      open(
        class extends MyModal {
          labelElement() {
            return useOutside ? outside : super.labelElement();
          }
        }
      );
      expect(dialog().getAttribute('aria-labelledby')).toBe(outside.id);

      useOutside = false;
      manager.redraw();
      expect(outside.id).toBe('');
      expect(names()).toEqual(['My Modal']);

      outside.remove();
    });

    test('set by the modal itself stays, until the modal removes it', () => {
      let loaded = false;

      open(
        class extends MyModal {
          oncreate(vnode: m.VnodeDOM<IInternalModalAttrs, this>) {
            super.oncreate(vnode);
            this.element.closest('.ModalManager')!.setAttribute('aria-labelledby', 'my-label');
          }

          inner() {
            return loaded ? super.inner() : 'Loading';
          }
        }
      );
      expect(dialog().getAttribute('aria-labelledby')).toBe('my-label');

      loaded = true;
      manager.redraw();
      expect(dialog().getAttribute('aria-labelledby')).toBe('my-label');

      dialog().removeAttribute('aria-labelledby');
      manager.redraw();
      expect(names()).toEqual(['My Modal']);

      dialog().setAttribute('aria-labelledby', 'my-label');
      manager.redraw();
      expect(dialog().getAttribute('aria-labelledby')).toBe('my-label');

      dialog().removeAttribute('aria-labelledby');
      manager.redraw();
      expect(names()).toEqual(['My Modal']);
    });

    test('can be an aria-label, for a modal with no element to name it by', () => {
      open(
        class extends MyModal {
          oncreate(vnode: m.VnodeDOM<IInternalModalAttrs, this>) {
            super.oncreate(vnode);
            this.element.closest('.ModalManager')!.setAttribute('aria-label', 'My label');
          }

          labelElement() {
            return null;
          }
        }
      );

      expect(dialog().getAttribute('aria-label')).toBe('My label');
      expect(names()).toBeNull();
    });
  });

  test('can show and close a modal', () => {
    const manager = mq(ModalManager, { state: app.modal });

    app.modal.show(MyModal);

    manager.redraw();

    expect(manager).toHaveElement('.ModalManager');
    expect(manager).toHaveElement('.ModalManager[data-modal-number="0"]');
    expect(manager).toHaveElement('.Modal');
    expect(manager).toContainRaw('Hello, world!');

    app.modal.close();

    manager.redraw();

    expect(manager).not.toHaveElement('.Modal');
    expect(manager).not.toContainRaw('Hello, world!');
  });

  test('can stack modals', () => {
    const manager = mq(ModalManager, { state: app.modal });

    app.modal.show(MyModal);
    app.modal.show(MySecondModal, {}, true);

    manager.redraw();

    expect(manager).toHaveElement('.ModalManager[data-modal-number="0"]');
    expect(manager).toHaveElement('.ModalManager[data-modal-number="1"]');
    expect(manager).toHaveElement('.Modal');
    expect(manager).toContainRaw('Hello, world!');
    expect(manager).toContainRaw('Really cool content');

    app.modal.close();

    manager.redraw();

    expect(manager).toHaveElement('.ModalManager[data-modal-number="0"]');
    expect(manager).not.toHaveElement('.ModalManager[data-modal-number="1"]');
    expect(manager).toHaveElement('.Modal');
    expect(manager).not.toContainRaw('Really cool content');
    expect(manager).toContainRaw('Hello, world!');

    app.modal.close();

    manager.redraw();

    expect(manager).not.toHaveElement('.ModalManager[data-modal-number="0"]');
    expect(manager).not.toHaveElement('.ModalManager[data-modal-number="1"]');
    expect(manager).not.toHaveElement('.Modal');
    expect(manager).not.toContainRaw('Hello, world!');
  });

  describe('closing', () => {
    let root: HTMLElement;
    let manager: ModalManager;

    // Mounted in the document: the manager finds the dialog it animates there.
    beforeEach(() => {
      root = document.body.appendChild(document.createElement('div'));
      m.mount(root, { view: () => m(ModalManager, { state: app.modal, oncreate: (vnode: any) => (manager = vnode.state) }) });
    });

    afterEach(() => {
      m.mount(root, null);
      root.remove();
    });

    // jsdom runs no CSS transitions, so the end of the hide animation is sent by hand.
    const finishHideAnimation = () => {
      document.body.querySelector('.ModalManager .Modal')!.dispatchEvent(new Event('transitionend'));
      m.redraw.sync();
    };

    test('a modal still closes when no transition event arrives', () => {
      app.modal.show(MyModal);
      m.redraw.sync();
      jest.useFakeTimers();
      try {
        const closed = jest.fn();

        manager.animateHide(closed);
        jest.advanceTimersByTime(1000);
        m.redraw.sync();

        expect(app.modal.isModalOpen()).toBe(false);
        expect(root.querySelector('.Modal')).toBeNull();
        expect(closed).toHaveBeenCalledTimes(1);
      } finally {
        jest.useRealTimers();
      }
    });

    test('the fallback waits for repeated CSS durations and delays', () => {
      app.modal.show(MyModal);
      m.redraw.sync();
      const dialog = root.querySelector('.Modal') as HTMLElement;
      dialog.style.transitionProperty = 'transform, opacity, top';
      dialog.style.transitionDuration = '200ms';
      dialog.style.transitionDelay = '0s, 0s, 500ms';
      jest.useFakeTimers();
      try {
        manager.animateHide();
        jest.advanceTimersByTime(650);
        expect(app.modal.isModalOpen()).toBe(true);
        jest.advanceTimersByTime(200);
        m.redraw.sync();
        expect(app.modal.isModalOpen()).toBe(false);
      } finally {
        jest.useRealTimers();
      }
    });

    test('a modal closes once its hide animation ends', () => {
      app.modal.show(MyModal);
      m.redraw.sync();

      manager.animateHide();
      finishHideAnimation();

      expect(app.modal.isModalOpen()).toBe(false);
    });

    test('a modal stops taking input as soon as it starts animating out', () => {
      app.modal.show(MyModal);
      app.modal.show(MySecondModal, {}, true);
      m.redraw.sync();

      const [below, closing] = Array.from(root.querySelectorAll<HTMLElement>('.ModalManager .Modal'));

      manager.animateHide();

      expect(closing.inert).toBe(true);
      expect(below.inert).toBeFalsy();

      closing.dispatchEvent(new Event('transitionend'));
      m.redraw.sync();

      expect(Array.from(root.querySelectorAll('.ModalManager .Modal'))).toEqual([below]);

      app.modal.close();
      m.redraw.sync();
    });

    test('a modal closed some other way while animating out does not stop later modals from closing', () => {
      app.modal.show(MyModal);
      m.redraw.sync();

      // Submitting a form starts the hide animation, and the page it leads to
      // closes the modal first (Page closes any open modal), removing the
      // dialog before its transition ends.
      manager.animateHide();
      app.modal.close();
      m.redraw.sync();

      app.modal.show(MySecondModal);
      m.redraw.sync();

      manager.animateHide();
      finishHideAnimation();

      expect(app.modal.isModalOpen()).toBe(false);
    });

    test('a late end to an old hide animation does not close a newer modal', () => {
      app.modal.show(MyModal);
      m.redraw.sync();

      const oldDialog = document.body.querySelector('.ModalManager .Modal')!;

      manager.animateHide();
      app.modal.show(MySecondModal);
      m.redraw.sync();

      oldDialog.dispatchEvent(new Event('transitionend'));
      m.redraw.sync();

      expect(app.modal.isModalOpen()).toBe(true);
      expect(app.modal.modal?.componentClass).toBe(MySecondModal);

      app.modal.close();
      m.redraw.sync();
    });

    test('the closed callback runs when the hide animation ends, but not when the modal was closed some other way first', () => {
      const closed = jest.fn();

      app.modal.show(MyModal);
      m.redraw.sync();

      jest.useFakeTimers();
      try {
        manager.animateHide(closed);
        app.modal.close();
        m.redraw.sync();
        jest.advanceTimersByTime(1000);

        expect(closed).not.toHaveBeenCalled();
      } finally {
        jest.useRealTimers();
      }

      app.modal.show(MySecondModal);
      m.redraw.sync();

      manager.animateHide(closed);
      finishHideAnimation();

      expect(closed).toHaveBeenCalledTimes(1);
      expect(app.modal.isModalOpen()).toBe(false);
    });

    test('a modal stacked on one that is animating out stays open, and the hidden one leaves the stack', () => {
      const dialog = (key: number) => document.body.querySelector(`.ModalManager[data-modal-key="${key}"] .Modal`)!;

      app.modal.show(MyModal);
      app.modal.show(MySecondModal, {}, true);
      m.redraw.sync();

      const [a, b] = app.modal.modalList.map((modal) => modal.key);

      // B starts animating out, and C is stacked before B's animation ends.
      manager.animateHide();
      app.modal.show(MyModal, {}, true);
      m.redraw.sync();

      const c = app.modal.modal!.key;

      dialog(b).dispatchEvent(new Event('transitionend'));
      m.redraw.sync();

      expect(app.modal.modalList.map((modal) => modal.key)).toEqual([a, c]);
      expect(app.modal.modal?.key).toBe(c);
      expect(document.body.querySelector(`.ModalManager[data-modal-key="${b}"]`)).toBeNull();

      // C closes with Escape, and A, visible again, becomes the current modal.
      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
      document.body.dispatchEvent(new KeyboardEvent('keyup', { key: 'Escape' }));
      dialog(c).dispatchEvent(new Event('transitionend'));
      m.redraw.sync();

      expect(app.modal.modal?.key).toBe(a);
      expect(dialog(a).classList.contains('out')).toBe(false);

      // A closes with a backdrop click.
      (document.body.querySelector(`.ModalManager[data-modal-key="${a}"] .ModalManager-invisibleBackdrop`) as HTMLElement).click();
      dialog(a).dispatchEvent(new Event('transitionend'));
      m.redraw.sync();

      expect(app.modal.isModalOpen()).toBe(false);
    });

    test('the release of an Escape pressed before a modal opened does not close it', () => {
      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
      app.modal.show(MyModal);
      m.redraw.sync();

      document.body.dispatchEvent(new KeyboardEvent('keyup', { key: 'Escape' }));
      expect(document.body.querySelector('.ModalManager .Modal')!.classList.contains('out')).toBe(false);

      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
      document.body.dispatchEvent(new KeyboardEvent('keyup', { key: 'Escape' }));
      finishHideAnimation();

      expect(app.modal.isModalOpen()).toBe(false);
    });

    test('a held Escape does not close a modal that opened while it was held', () => {
      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
      app.modal.show(MyModal);
      m.redraw.sync();

      document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', repeat: true }));
      document.body.dispatchEvent(new KeyboardEvent('keyup', { key: 'Escape' }));
      expect(document.body.querySelector('.ModalManager .Modal')!.classList.contains('out')).toBe(false);

      app.modal.close();
      m.redraw.sync();
    });

    test('a late end to an old hide animation does not end the hide of a newer modal early', () => {
      app.modal.show(MyModal);
      app.modal.show(MySecondModal, {}, true);
      m.redraw.sync();

      const [a, b] = app.modal.modalList.map((modal) => modal.key);
      const dialogB = document.body.querySelector(`.ModalManager[data-modal-key="${b}"] .Modal`)!;

      // B starts animating out, C is stacked, and C starts animating out too.
      manager.animateHide();
      app.modal.show(MySecondModal, {}, true);
      m.redraw.sync();
      const c = app.modal.modal!.key;
      manager.animateHide();

      dialogB.dispatchEvent(new Event('transitionend'));
      m.redraw.sync();

      // C is still the one closing.
      expect(app.modal.modal?.key).toBe(c);
      expect(manager['modalClosing']).toBe(true);

      document.body.querySelector(`.ModalManager[data-modal-key="${c}"] .Modal`)!.dispatchEvent(new Event('transitionend'));
      m.redraw.sync();

      expect(app.modal.modal?.key).toBe(a);

      app.modal.close();
      m.redraw.sync();
    });
  });
});

class MyModal extends Modal {
  className(): string {
    return '';
  }

  content(): m.Children {
    return 'Hello, world!';
  }

  title() {
    return 'My Modal';
  }
}

class MySecondModal extends Modal {
  className(): string {
    return '';
  }

  content() {
    return 'Really cool content';
  }

  title() {
    return 'My Second Modal';
  }
}
