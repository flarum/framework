import Component from '../Component';
import { type FocusableElement } from 'tabbable';
import { FocusTrap } from '../utils/focusTrap';
import type ModalManagerState from '../states/ModalManagerState';
import type Mithril from 'mithril';
interface IModalManagerAttrs {
    state: ModalManagerState;
}
/**
 * The `ModalManager` component manages one or more modal dialogs. Stacking modals
 * is supported. Multiple dialogs can be shown at once; loading a new component
 * into the ModalManager will overwrite the previous one.
 */
export default class ModalManager extends Component<IModalManagerAttrs> {
    protected focusTrap: FocusTrap | undefined;
    protected lastSetFocusTrap: number | undefined;
    protected closeWatcher: CloseWatcher | undefined;
    protected lastCloseWatcherKey: number | undefined;
    protected modalClosing: boolean;
    protected closingModalKey: number | undefined;
    protected removed: boolean;
    protected keyUpListener: null | ((e: KeyboardEvent) => void);
    protected keyDownListener: null | ((e: KeyboardEvent) => void);
    protected escapeDownModalKey: number | undefined;
    view(vnode: Mithril.VnodeDOM<IModalManagerAttrs, this>): Mithril.Children;
    oncreate(vnode: Mithril.VnodeDOM<IModalManagerAttrs, this>): void;
    onbeforeremove(vnode: Mithril.VnodeDOM<IModalManagerAttrs, this>): void;
    onremove(vnode: Mithril.VnodeDOM<IModalManagerAttrs, this>): void;
    onupdate(vnode: Mithril.VnodeDOM<IModalManagerAttrs, this>): void;
    /**
     * A dialog can still be sliding in from below the screen, where the browser would
     * scroll it to the control and leave a tall one scrolled down. The trap's own
     * `preventScroll` also applies when Tab wraps around, which does need to scroll.
     */
    protected focusInitially(dialog: HTMLElement, autofocus: HTMLElement | null): FocusableElement;
    /**
     * Get current active dialog
     */
    private get activeDialogElement();
    animateShow(readyCallback?: () => void): void;
    /**
     * Animates the current modal out, then closes it.
     *
     * `closedCallback` runs when the hide animation ends, or after its CSS duration
     * if no transition event arrives. If the modal is closed
     * some other way before then, such as by a page change (Page closes any open
     * modal) or by a non-stacked modal replacing it, its dialog is removed, the
     * animation never ends and `closedCallback` does not run. It is not run in
     * that case because whatever closed the modal may already have moved on: a
     * callback that changes the route, for example, would close the new modal too.
     */
    animateHide(closedCallback?: () => void): void;
    protected handleEscPress(e: KeyboardEvent): void;
    protected handlePossibleBackdropClick(e: MouseEvent): void;
    protected onBackdropTransitionEnd(e: TransitionEvent): void;
}
export {};
