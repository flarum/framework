import Modal from './Modal';
import type { IInternalModalAttrs } from './Modal';
import RequestError from '../utils/RequestError';
import Mithril from 'mithril';
export interface IFormModalAttrs extends IInternalModalAttrs {
}
/**
 * The `FormModal` component displays a modal dialog, wrapped in a form.
 * Subclasses should implement the `className`, `title`, and `content` methods.
 */
export default abstract class FormModal<ModalAttrs extends IFormModalAttrs = IFormModalAttrs, CustomState = undefined> extends Modal<ModalAttrs, CustomState> {
    /**
     * Whether `loading` was set by a submit.
     */
    protected submitSetLoading: boolean;
    wrapper(children: Mithril.Children): Mithril.Children;
    /**
     * A second submit can land before the redraw that makes the button ignore it.
     *
     * Modals also set `loading` while they fetch what they show, which doesn't stop a submit.
     */
    protected submitOnce(e: SubmitEvent): void;
    /**
     * Handle the modal form's submit event.
     */
    onsubmit(e: SubmitEvent): void;
    /**
     * Callback executed when the modal is shown and ready to be interacted with.
     *
     * @remark Focuses the first input in the modal.
     */
    onready(): void;
    /**
     * Shows an alert describing an error returned from the API, and gives focus to
     * the first relevant field involved in the error.
     *
     * @return `false` if the modal is dismissed: as a request's `errorHandler`, that
     * leaves the error to the default handler, which shows it on the page. An
     * override should return what `super.onerror()` does.
     */
    onerror(error: RequestError): void | false | Promise<void | false>;
}
