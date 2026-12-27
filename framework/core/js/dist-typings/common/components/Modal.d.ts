import Component from '../Component';
import { AlertAttrs } from './Alert';
import type Mithril from 'mithril';
import type ModalManagerState from '../states/ModalManagerState';
import type ModalManager from './ModalManager';
export interface IInternalModalAttrs {
    state: ModalManagerState;
    animateShow: ModalManager['animateShow'];
    animateHide: ModalManager['animateHide'];
}
export interface IDismissibleOptions {
    viaCloseButton: boolean;
    viaEscKey: boolean;
    viaBackdropClick: boolean;
}
/**
 * The `Modal` component displays a modal dialog, wrapped in a form. Subclasses
 * should implement the `className`, `title`, and `content` methods.
 */
export default abstract class Modal<ModalAttrs extends IInternalModalAttrs = IInternalModalAttrs, CustomState = undefined> extends Component<ModalAttrs, CustomState> {
    /**
     * Can the model be dismissed with a close button (X)?
     *
     * If `false`, no close button is shown.
     */
    protected static readonly isDismissibleViaCloseButton: boolean;
    /**
     * Can the modal be dismissed by pressing the Esc key on a keyboard?
     */
    protected static readonly isDismissibleViaEscKey: boolean;
    /**
     * Can the modal be dismissed via a click on the backdrop.
     */
    protected static readonly isDismissibleViaBackdropClick: boolean;
    static get dismissibleOptions(): IDismissibleOptions;
    protected loading: boolean;
    /**
     * Attributes for an alert component to show below the header.
     */
    alertAttrs: AlertAttrs | null;
    /**
     * The element `updateLabel()` last named the dialog by, and its id at the time.
     */
    protected dialogLabel: Element | null;
    protected dialogLabelId: string | null;
    oncreate(vnode: Mithril.VnodeDOM<ModalAttrs, this>): void;
    onupdate(vnode: Mithril.VnodeDOM<ModalAttrs, this>): void;
    onbeforeremove(vnode: Mithril.VnodeDOM<ModalAttrs, this>): Promise<void> | void;
    view(): JSX.Element;
    protected wrapper(children: Mithril.Children): Mithril.Children;
    protected inner(): Mithril.Children;
    /**
     * Get the class name to apply to the modal.
     */
    abstract className(): string;
    /**
     * Get the title of the modal dialog.
     */
    abstract title(): Mithril.Children;
    /**
     * Get the element whose text names the dialog for assistive technology, or
     * `null` to name it another way, such as with an `aria-label`.
     */
    labelElement(): Element | null;
    /**
     * Points the dialog, which the `ModalManager` draws around the modal, at its
     * label. An `aria-labelledby` that something else has set is left as it is.
     */
    protected updateLabel(): void;
    /**
     * Get the content of the modal.
     */
    abstract content(): Mithril.Children;
    /**
     * Callback executed when the modal is shown and ready to be interacted with.
     */
    onready(): void;
    /**
     * Hides the modal. Does nothing if it is already dismissed.
     */
    hide(): void;
    /**
     * Whether the modal is closed or fading out, so nothing it shows would be seen.
     */
    protected isDismissed(): boolean;
    /**
     * The key the `ModalManager` shows the modal under, or `null` if it isn't drawn in one.
     */
    protected managedKey(): number | null;
    /**
     * Sets `loading` to false and triggers a redraw.
     */
    loaded(): void;
    protected get dismissibleOptions(): IDismissibleOptions;
}
