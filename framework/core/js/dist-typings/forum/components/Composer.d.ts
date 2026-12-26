/**
 * The `Composer` component displays the composer. It can be loaded with a
 * content component with `load` and then its position/state can be altered with
 * `show`, `hide`, `close`, `minimize`, `fullScreen`, and `exitFullScreen`.
 */
export default class Composer extends Component<import("../../common/Component").ComponentAttrs, undefined> {
    constructor();
    oninit(vnode: any): void;
    /**
     * Whether or not the composer currently has focus.
     *
     * @type {Boolean}
     */
    active: boolean | undefined;
    prevPosition: any;
    textEditorBuilt: boolean | undefined;
    view(): JSX.Element;
    onupdate(vnode: any): void;
    onTextEditorBuilt(): void;
    updateContainer(): void;
    oncreate(vnode: any): void;
    handlers: {} | undefined;
    onremove(vnode: any): void;
    onresize(): void;
    lastWidth: any;
    /**
     * Keep a composer that covers the screen within the part of it that can be
     * seen, as a soft keyboard opens or the browser scrolls to the focused field.
     */
    onviewportchange(): void;
    screenChanged(): void;
    lastHeight: number | undefined;
    wasPhone: boolean | undefined;
    screenTransition: boolean | undefined;
    /**
     * Add the necessary event handlers to the composer's handle so that it can
     * be used to resize the composer.
     */
    configHandle(vnode: any): void;
    /**
     * Resize the composer according to pointer movement: mouse, touch or pen.
     *
     * @param {MouseEvent} e
     */
    onmousemove(e: MouseEvent): void;
    /**
     * Finish resizing the composer when the pointer is released, or the
     * browser cancels it.
     *
     * @param {MouseEvent} [e]
     */
    onmouseup(e?: MouseEvent): void;
    handle: any;
    pointerId: any;
    /**
     * Another finger, or a mouse on a touch screen laptop, mustn't move or end the drag.
     * Calls without a pointer event, as from extensions, always count.
     */
    isDragPointer(e: any): boolean;
    /**
     * Draw focus to the first focusable content element (the text editor).
     */
    focus(): void;
    /**
     * Update the DOM to reflect the composer's current height. This involves
     * setting the height of the composer's root element, and adjusting the height
     * of any flexible elements inside the composer's body.
     */
    updateHeight(): void;
    updateTop(): void;
    /**
     * How far the visible part of the page is from the top of the window. Safari
     * moves it down to make room for the soft keyboard.
     *
     * @return {number}
     */
    viewportTop(): number;
    updateScrollLock(): void;
    /**
     * Update the amount of padding-bottom on the body so that the page's
     * content will still be visible above the composer when the page is
     * scrolled right to the bottom.
     */
    updateBodyPadding(): void;
    /**
     * Trigger the right animation depending on the desired new position.
     */
    animatePositionChange(): void;
    /**
     * Animate the Composer into the new position by changing the height.
     */
    animateHeightChange(): JQuery.Promise<JQuery<HTMLElement>, any, any>;
    /**
     * Show the Composer backdrop.
     */
    showBackdrop(): void;
    $backdrop: JQuery<HTMLElement> | undefined;
    /**
     * Hide the Composer backdrop.
     */
    hideBackdrop(): void;
    /**
     * Animate the composer sliding up from the bottom to take its normal height,
     * or bring it up full screen.
     *
     * @private
     */
    private show;
    /**
     * Animate closing the composer.
     *
     * @private
     */
    private hide;
    /**
     * Shrink the composer until only its title is visible.
     *
     * @private
     */
    private minimize;
    focusRestoreControl: boolean | undefined;
    /**
     * Build an item list for the composer's controls.
     *
     * @return {ItemList<import('mithril').Children>}
     */
    controlItems(): ItemList<import("mithril").Children>;
    /**
     * Initialize default Composer height.
     */
    initializeHeight(): void;
    /**
     * Default height of the Composer in case none is saved.
     * @returns {number}
     */
    defaultHeight(): number;
    /**
     * Save a new Composer height and update the DOM.
     * @param {number} height
     */
    changeHeight(height: number): void;
}
import Component from '../../common/Component';
import ItemList from '../../common/utils/ItemList';
