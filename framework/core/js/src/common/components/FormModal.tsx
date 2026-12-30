import Modal from './Modal';
import type { IInternalModalAttrs } from './Modal';
import RequestError from '../utils/RequestError';
import Mithril from 'mithril';

export interface IFormModalAttrs extends IInternalModalAttrs {}

/**
 * The `FormModal` component displays a modal dialog, wrapped in a form.
 * Subclasses should implement the `className`, `title`, and `content` methods.
 */
export default abstract class FormModal<ModalAttrs extends IFormModalAttrs = IFormModalAttrs, CustomState = undefined> extends Modal<
  ModalAttrs,
  CustomState
> {
  /**
   * Whether `loading` was set by a submit.
   */
  protected submitSetLoading: boolean = false;

  wrapper(children: Mithril.Children): Mithril.Children {
    if (!this.loading) this.submitSetLoading = false;

    return <form onsubmit={this.submitOnce.bind(this)}>{children}</form>;
  }

  /**
   * A second submit can land before the redraw that makes the button ignore it.
   *
   * Modals also set `loading` while they fetch what they show, which doesn't stop a submit.
   */
  protected submitOnce(e: SubmitEvent): void {
    if (this.loading && this.submitSetLoading) {
      e.preventDefault();
      return;
    }

    const wasLoading = this.loading;
    const result = this.onsubmit(e);

    this.submitSetLoading = this.loading && !wasLoading;

    return result;
  }

  /**
   * Handle the modal form's submit event.
   */
  onsubmit(e: SubmitEvent): void {
    // ...
  }

  /**
   * Callback executed when the modal is shown and ready to be interacted with.
   *
   * @remark Focuses the first input in the modal.
   */
  onready(): void {
    this.$().find('input, select, textarea').first().trigger('focus').trigger('select');
  }

  /**
   * Shows an alert describing an error returned from the API, and gives focus to
   * the first relevant field involved in the error.
   *
   * @return `false` if the modal is dismissed: as a request's `errorHandler`, that
   * leaves the error to the default handler, which shows it on the page. An
   * override should return what `super.onerror()` does.
   */
  onerror(error: RequestError): void | false | Promise<void | false> {
    if (this.isDismissed()) return false;

    this.alertAttrs = error.alert;

    // Fields disabled while loading can't take focus, so they are drawn enabled
    // for it. The caller still clears `loading` itself, as another request may own it.
    const loading = this.loading;
    this.loading = false;
    m.redraw.sync();

    if (error.status === 422 && error.response?.errors?.length) {
      for (const err of error.response.errors as any[]) {
        const pointer = err?.source?.pointer;

        if (typeof pointer !== 'string') {
          continue;
        }

        const match = /^\/data\/(?:attributes|relationships)\/([^/]+)/.exec(pointer);

        if (!match) {
          continue;
        }

        const name = match[1].replace(/~1/g, '/').replace(/~0/g, '~');
        const $field = this.$(`form [name="${$.escapeSelector(name)}"]`).filter(':enabled');

        if ($field.length === 0) {
          continue;
        }

        // Radio buttons share a name: the chosen one is where the keyboard enters the group.
        const $checked = $field.filter(':checked');

        ($checked.length ? $checked : $field).first().trigger('focus').trigger('select');

        break;
      }
    } else {
      this.onready();
    }

    this.loading = loading;
    m.redraw();
  }
}
