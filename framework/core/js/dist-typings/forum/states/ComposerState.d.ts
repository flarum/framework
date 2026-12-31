import type Mithril from 'mithril';
import Stream from '../../common/utils/Stream';
import type EditorDriverInterface from '../../common/utils/EditorDriverInterface';
import type ComposerBody from '../components/ComposerBody';
import type Discussion from '../../common/models/Discussion';
declare class ComposerState {
    static Position: {
        HIDDEN: string;
        NORMAL: string;
        MINIMIZED: string;
        FULLSCREEN: string;
    };
    /**
     * The composer's current position.
     */
    position: string;
    /**
     * Whether the composer went full screen only because the screen is short,
     * so it docks again when the screen is no longer short.
     */
    protected fullScreenForShortScreen: boolean;
    /**
     * Whether the screen was short when it last changed shape. A soft keyboard
     * shrinking the window mustn't make a tall screen count as short.
     */
    protected shortScreen?: boolean;
    /**
     * The composer's intended height, which can be modified by the user
     * (by dragging the composer handle).
     */
    height: number | null;
    /**
     * The dynamic component being shown inside the composer.
     */
    body: any;
    /**
     * A reference to the text editor that allows text manipulation.
     */
    editor: EditorDriverInterface | null;
    /**
     * Promise that resolves once the text editor has been built and assigned.
     * Reset each time a new composer body is loaded via `load()`.
     */
    protected _editorReadyPromise: Promise<void>;
    protected _resolveEditorReady: () => void;
    /**
     * Returns a promise that resolves when the text editor is ready.
     * Resolves immediately if the editor is already available.
     */
    editorReady(): Promise<void>;
    /**
     * Resolve the editorReady promise. Called by the Composer component once
     * the TextEditor has been built and `composer.editor` is set.
     */
    resolveEditorReady(): void;
    /**
     * If the composer was loaded and mounted.
     */
    mounted: boolean;
    protected keyboardHolder?: HTMLInputElement;
    protected onExit: {
        callback: () => boolean;
        message: string;
    } | null;
    protected pendingExitConfirmation: Promise<boolean> | null;
    /**
     * Fields of the composer.
     */
    fields: Record<string, Stream<any>> & {
        content: Stream<string>;
    };
    constructor();
    /**
     * Load a content component into the composer.
     *
     */
    load(componentClass: () => Promise<any & {
        default: ComposerBody;
    }> | ComposerBody, attrs: object): Promise<(() => Promise<any & {
        default: ComposerBody;
    }> | ComposerBody) | undefined>;
    /**
     * Clear the composer's content component.
     */
    clear(): void;
    /**
     * Show the composer.
     */
    show(): Promise<void>;
    /**
     * Close the composer.
     */
    hide(): void;
    /**
     * Bring up the soft keyboard on iOS while the composer opens.
     *
     * iOS opens it only for a field focused during the tap itself, and the
     * composer's own fields come later: they load on demand and slide in. Once
     * open, it stays when the focus moves on to them from another field.
     */
    holdKeyboard(): void;
    /**
     * Remove the field `holdKeyboard()` added. The keyboard closes with it,
     * unless the focus has moved on to another field.
     */
    releaseKeyboard(): void;
    /**
     * Pass on what the user typed before the composer's own field was ready.
     */
    protected insertEarlyTyping(text: string): void;
    /**
     * Whether the browser ignores a field focused after the tap when it comes to
     * the keyboard. All of them on iOS do, and only they support this property.
     */
    protected keyboardNeedsTap(): boolean;
    /**
     * Confirm with the user so they don't lose their content, then close the
     * composer.
     */
    close(): Promise<void>;
    /**
     * Minimize the composer. Has no effect if the composer is hidden.
     */
    minimize(): void;
    /**
     * Take the composer into fullscreen mode. Has no effect if the composer is
     * hidden.
     */
    fullScreen(): void;
    /**
     * Exit fullscreen mode.
     */
    exitFullScreen(): void;
    /**
     * Determine whether the body matches the given component class and data.
     *
     * @param type The component class to check against. Subclasses are accepted as well.
     * @param data
     */
    bodyMatches(type: object | string, data?: any): boolean;
    /**
     * Determine whether or not the Composer is visible.
     *
     * True when the composer is displayed on the screen and has a body component.
     * It could be open in "normal" or full-screen mode, or even minimized.
     *
     * @returns {boolean}
     */
    isVisible(): boolean;
    /**
     * Determine whether or not the Composer is covering the screen.
     *
     * This will be true if the Composer is in full-screen mode on desktop,
     * or if we are on a mobile device, where we always consider the composer as full-screen..
     *
     * @return {boolean}
     */
    isFullScreen(): boolean;
    /**
     * Whether the composer is open over the whole screen, rather than docked,
     * minimized or hidden.
     */
    coversScreen(): boolean;
    /**
     * Whether the page behind the composer stays still, as on a phone or a short
     * screen, where nothing of it shows.
     */
    locksPage(): boolean;
    /**
     * Whether to focus the composer's fields without letting the browser scroll
     * to them (see `focusInPlace()`). Only iOS needs that, and only where the
     * fields are sure to be in view: a docked composer may have to move above the
     * soft keyboard, a small phone or one held sideways may not have room for the
     * editor, a zoomed page may show another part of the composer, and a page in
     * a frame can't tell which part of it is on the screen.
     */
    focusesInPlace(): boolean;
    /**
     * Whether the composer covers a screen with too little of it visible for the
     * usual spacing, as on a phone held sideways with its soft keyboard up.
     */
    isCompact(): boolean;
    /**
     * The height of the screen that a soft keyboard leaves visible. Browsers
     * shrink only the visual viewport for it, not the window.
     */
    protected visibleHeight(): number;
    /**
     * Whether the screen is wider than a phone's but too short for the page and
     * a docked composer to share it, as on a phone held sideways.
     */
    isShortScreen(): boolean;
    protected measureShortScreen(): boolean;
    /**
     * Fit the composer's position to a screen that has changed shape, as when
     * the device is rotated.
     */
    screenChanged(): void;
    /**
     * Check whether or not the user is currently composing a reply to a
     * discussion.
     *
     * @param {import('../../common/models/Discussion').default} discussion
     * @return {boolean}
     */
    composingReplyTo(discussion: Discussion): boolean;
    /**
     * Ask the user whether to discard their content, when closing the composer
     * would lose it.
     *
     * @return Whether the composer may close.
     */
    confirmExit(): Promise<boolean>;
    /**
     * Whether `confirmExit()` is waiting for the user's answer. `app.confirm()` doesn't
     * block timers, so timed work such as autosaving can check this to wait for it.
     */
    isConfirmingExit(): boolean;
    /**
     * Whether closing the composer would lose the user's content: by default, what
     * the `preventClosingWhen()` callback returns. Override it when the content is
     * kept elsewhere, such as in a saved draft. `ComposerBody` also asks it before
     * the browser leaves the page.
     */
    hasUnsavedChanges(): boolean;
    /**
     * Whether to ask the user before closing the composer or replacing its body.
     * `load()`, `close()` and `confirmExit()` all check it; leaving the page doesn't.
     */
    needsExitConfirmation(): boolean;
    /**
     * The message `confirmExit()` asks with: by default, the one given to `preventClosingWhen()`.
     */
    exitConfirmationMessage(): Mithril.Children;
    /**
     * Confirm with the user that they want to close the composer and lose their
     * content.
     *
     * @deprecated Use `confirmExit()`, which asks in a Flarum dialog rather than the browser's.
     *
     * @return Whether or not the exit was cancelled.
     */
    preventExit(): boolean | void;
    /**
     * Configure when / what to ask the user before closing the composer.
     *
     * The provided callback will be used to determine whether asking for
     * confirmation is necessary. If the callback returns true at the time of
     * closing, the provided text will be shown with `app.confirm()`.
     */
    preventClosingWhen(callback: () => boolean, message: string): void;
    /**
     * Minimum height of the Composer.
     * @returns {number}
     */
    minimumHeight(): number;
    /**
     * Maximum height of the Composer.
     */
    maximumHeight(): number;
    protected availableHeight(): number;
    /**
     * Computed the composer's current height, based on the intended height, and
     * the composer's current state. This will be applied to the composer
     * content's DOM element.
     */
    computedHeight(): number | string;
}
export default ComposerState;
