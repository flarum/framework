import type PageState from '../states/PageState';
/**
 * Stops the page from scrolling while something covers it, such as a modal,
 * without moving it. The page is released once everything that locked it has
 * unlocked it.
 */
declare class PageScrollLock {
    protected holders: Set<unknown>;
    protected bodyPadding: string | undefined;
    protected listeners: {
        touchstart: (e: TouchEvent) => void;
        touchmove: (e: TouchEvent) => void;
        focusin: () => void;
        focusout: () => void;
        use: (e: Event) => void;
        scroll: () => void;
    };
    protected drag: {
        x: number;
        y: number;
        scrollers: Element[];
        hasSlider: boolean;
    } | undefined;
    protected readerScrollTop: number;
    protected readerPage: PageState | undefined;
    protected keyboardScrollTop: number | undefined;
    protected fieldInUse: boolean;
    protected restoreTimeout: ReturnType<typeof setTimeout> | undefined;
    lock(holder: unknown): void;
    unlock(holder: unknown): void;
    /**
     * Whether the page is where the keyboard needs it, rather than where the
     * reader left it. It goes back there afterwards.
     */
    movedForKeyboard(): boolean;
    /**
     * Keeps the reader's place when content is added or removed above it.
     */
    shift(by: number): void;
    /**
     * Makes where the page is now the reader's place, after taking them there.
     */
    rememberPlace(): void;
    protected hideOverflow(): void;
    protected restoreOverflow(): void;
    /**
     * Browsers on iOS scroll the page despite its hidden overflow while the
     * keyboard is open (https://webkit.org/b/240860) and, before 26.4, while the
     * toolbar is collapsed (https://webkit.org/b/240859). Only they support this
     * property; an iPad's user agent is a Mac's.
     */
    protected scrollsRegardless(): boolean;
    protected addListeners(): void;
    protected removeListeners(): void;
    protected onTouchStart(e: TouchEvent): void;
    protected onTouchMove(e: TouchEvent): void;
    protected onFocusIn(): void;
    protected onFocusOut(): void;
    protected onUse(e: Event): void;
    protected onScroll(): void;
    protected keyboardOpen(): boolean;
    protected focusedField(): Element | undefined;
    protected restoreScroll(): void;
    protected canScroll(element: Element, x: number, y: number): boolean;
    protected supports(property: string, value: string): boolean;
}
declare const _default: PageScrollLock;
export default _default;
