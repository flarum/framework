/**
 * The `TextEditor` component displays a textarea with controls, including a
 * submit button.
 *
 * ### Attrs
 *
 * - `composer`
 * - `submitLabel`
 * - `value`
 * - `placeholder`
 * - `disabled`
 * - `preview`
 * - `onTextEditorBuilt`
 */
export default class TextEditor extends Component<import("../Component").ComponentAttrs, undefined> {
    constructor();
    oninit(vnode: any): void;
    /**
     * The value of the editor.
     *
     * @type {String}
     */
    value: string | undefined;
    /**
     * Whether the editor is disabled.
     */
    disabled: any;
    /**
     * Whether the editor is loading.
     */
    loading: boolean | undefined;
    /**
     * Async operations to complete before the editor is ready.
     */
    _loaders: any[] | undefined;
    /**
     * Where each dropdown was last placed.
     *
     * @type {Map<HTMLElement, [start: number, end: number, minHeight: number]>}
     */
    placedDropdowns: Map<HTMLElement, [start: number, end: number, minHeight: number]> | undefined;
    view(): JSX.Element;
    oncreate(vnode: any): void;
    onviewportresize: (() => number) | undefined;
    onremove(vnode: any): void;
    onbuild(): void;
    onupdate(vnode: any): void;
    _load(): Promise<void>;
    buildEditorParams(): {
        classNames: string[];
        disabled: any;
        placeholder: any;
        value: string | undefined;
        oninput: (value: string) => void;
        inputListeners: never[];
        onsubmit: () => void;
    };
    buildEditor(dom: any): BasicEditorDriver;
    /**
     * Show a dropdown beside the text it's about, such as what it completes.
     *
     * The dropdown must be inside the editor's container and able to scroll. It's
     * placed again when a soft keyboard resizes the editor, until it's hidden.
     *
     * @param {HTMLElement} dropdown
     * @param {number} start Where the text starts in the editor.
     * @param {number} end Where the text ends in the editor.
     * @param {number} minHeight The least height worth shrinking the dropdown to.
     */
    placeDropdown(dropdown: HTMLElement, start: number, end: number, minHeight?: number): void;
    repositionDropdowns(): void;
    /**
     * Build an item list for the text editor controls.
     *
     * @return {ItemList<import('mithril').Children>}
     */
    controlItems(): ItemList<import("mithril").Children>;
    /**
     * Build an item list for the toolbar controls.
     *
     * @return {ItemList<import('mithril').Children>}
     */
    toolbarItems(): ItemList<import("mithril").Children>;
    /**
     * Handle input into the textarea.
     *
     * @param {string} value
     */
    oninput(value: string): void;
    /**
     * Handle the submit button being clicked.
     */
    onsubmit(): void;
}
import Component from '../Component';
import BasicEditorDriver from '../utils/BasicEditorDriver';
import ItemList from '../utils/ItemList';
