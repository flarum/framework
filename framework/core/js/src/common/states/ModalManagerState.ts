import app from '../app';
import type Component from '../Component';
import Modal, { IDismissibleOptions } from '../components/Modal';

/**
 * Ideally, `show` would take a higher-kinded generic, ala:
 *  `show<Attrs, C>(componentClass: C<Attrs>, attrs: Attrs): void`
 * Unfortunately, TypeScript does not support this:
 * https://github.com/Microsoft/TypeScript/issues/1213
 * Therefore, we have to use this ugly, messy workaround.
 */
type UnsafeModalClass = ComponentClass<any, Modal> & { get dismissibleOptions(): IDismissibleOptions; component: typeof Component.component };

/**
 * Alternatively, `show` takes an async function that returns a modal class.
 * This is useful for lazy-loading modals.
 */
type AsyncModalClass = () => Promise<any & { default: UnsafeModalClass }>;

type ModalItem = {
  componentClass: UnsafeModalClass;
  attrs?: Record<string, unknown>;
  key: number;
};

/**
 * Class used to manage modal state.
 *
 * Accessible on the `app` object via `app.modal` property.
 */
export default class ModalManagerState {
  /**
   * @internal
   */
  modal: ModalItem | null = null;

  /**
   * @internal
   */
  modalList: ModalItem[] = [];

  /**
   * @internal
   */
  backdropShown: boolean = false;

  /**
   * @internal
   */
  loadingModal: boolean = false;

  /**
   * Used to force re-initialization of modals if a modal
   * is replaced by another of the same type. Keys follow the order
   * modals were requested in.
   */
  private key = 0;

  /**
   * The key of the last modal shown without being stacked, whether or not it is still open.
   */
  protected lastShownKey = -1;

  /**
   * Shows a modal dialog.
   *
   * If `stackModal` is `true`, the modal will be shown on top of the current modal.
   *
   * If a value for `stackModal` is not provided, opening a new modal will close
   * any others currently being shown for backwards compatibility. If one requested
   * later has replaced it before it loaded, it isn't shown at all; the promise still resolves.
   *
   * Rejects, and logs the error, if the modal can't be loaded or queued for display; errors in its view don't reject.
   * The returned promise needs no `.catch`, but promises chained from it and async functions that await it do.
   *
   * @example <caption>Show a modal</caption>
   * app.modal.show(MyCoolModal, { attr: 'value' });
   *
   * @example <caption>Show a modal from a lifecycle method (`oncreate`, `view`, etc.)</caption>
   * // This "hack" is needed due to quirks with nested redraws in Mithril.
   * setTimeout(() => app.modal.show(MyCoolModal, { attr: 'value' }), 0);
   *
   * @example <caption>Stacking modals</caption>
   * app.modal.show(MyCoolStackedModal, { attr: 'value' }, true);
   */
  show(componentClass: UnsafeModalClass | AsyncModalClass, attrs: Record<string, unknown> = {}, stackModal: boolean = false): Promise<void> {
    const shown = this.showModal(componentClass, attrs, stackModal);
    shown.catch((error) => console.error(error));

    return shown;
  }

  /**
   * @internal
   */
  protected async showModal(componentClass: UnsafeModalClass | AsyncModalClass, attrs: Record<string, unknown>, stackModal: boolean): Promise<void> {
    const key = this.key++;

    if (!(componentClass?.prototype instanceof Modal) && typeof componentClass !== 'function') {
      throw new Error('The ModalManager can only show Modals.');
    }

    if (!(componentClass.prototype instanceof Modal)) {
      this.loadingModal = true;
      m.redraw.sync();

      componentClass = componentClass as AsyncModalClass;
      try {
        componentClass = (await componentClass()).default;
      } catch (error) {
        app.alerts.show({ type: 'error' }, app.translator.trans('core.lib.error.generic_message'));
        m.redraw();
        throw error;
      } finally {
        this.loadingModal = false;
      }
    }

    if (!stackModal) {
      // One requested later has already taken its place. Stacked modals replace
      // nothing, and `app.confirm()` only answers once its modal has been shown.
      if (key < this.lastShownKey) return;
      this.lastShownKey = key;

      // The loading indicator of one this replaces would cover it.
      this.loadingModal = false;
    }

    this.backdropShown = true;
    m.redraw.sync();

    // We use requestAnimationFrame here, since we need to wait for the backdrop to be added
    // to the DOM before actually adding the modal to the modal list.
    //
    // This is because we use RAF inside the ModalManager onupdate lifecycle hook, and if we
    // skip this RAF call, the hook will attempt to add a focus trap to the newly added
    // modal before it's in the DOM.
    requestAnimationFrame(() => {
      componentClass = componentClass as UnsafeModalClass;

      // Set current modal
      this.modal = { componentClass, attrs, key };

      // We want to stack this modal
      if (stackModal) {
        // Remember previously opened modal and add new modal to the modal list
        this.modalList.push(this.modal);
      } else {
        // Override last modals
        this.modalList = [this.modal];
      }

      m.redraw();
    });
  }

  /**
   * Closes the topmost currently open dialog, if one is open.
   */
  close(): void {
    if (!this.modal) return;

    // If there are two modals, remove the most recent one
    if (this.modalList.length > 1) {
      // Remove last modal from list
      this.modalList.pop();

      // Open last modal from list
      this.modal = this.modalList[this.modalList.length - 1];
    } else {
      // Reset state
      this.modal = null;
      this.modalList = [];
    }

    m.redraw();
  }

  /**
   * Removes the modal with the given key, wherever it is in the stack. If it
   * is the topmost one, this is the same as `close()`.
   *
   * @internal
   */
  remove(key: number): void {
    if (this.modal?.key === key) return this.close();

    const index = this.modalList.findIndex((modal) => modal.key === key);
    if (index === -1) return;

    this.modalList.splice(index, 1);

    m.redraw();
  }

  /**
   * Checks if a modal is currently open.
   *
   * @return `true` if a modal dialog is currently open, otherwise `false`.
   */
  isModalOpen(): boolean {
    return !!this.modal;
  }
}
