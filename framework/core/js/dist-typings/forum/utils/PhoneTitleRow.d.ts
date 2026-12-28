import ScrollListener from '../../common/utils/ScrollListener';
import type PageState from '../../common/states/PageState';
import type PostStreamState from '../states/PostStreamState';
/**
 * Hides the row below the phone header while the reader scrolls down, and
 * brings it back when they scroll up or reach the top of the page.
 */
export default class PhoneTitleRow {
    /**
     * How far the reader scrolls down, in pixels, before the row hides.
     */
    static hideAfter: number;
    /**
     * How far they scroll up before it comes back. It covers what they scrolled
     * to, so a line or two to reread something doesn't bring it.
     */
    static showAfter: number;
    /**
     * How long the page is still, in milliseconds, before a movement counts as
     * the start of another scroll.
     */
    static pause: number;
    protected appElement: HTMLElement;
    protected scrollListener: ScrollListener;
    protected page: PageState | null;
    protected lastTop: number;
    protected stream: PostStreamState | null;
    protected lastAdjustment: number;
    protected locked: boolean;
    protected direction: number;
    protected pending: number;
    protected lastMoved: number;
    protected position: number;
    protected turn: number;
    start(): void;
    stop(): void;
    update(top?: number): void;
    protected track(delta: number): void;
    protected reset(): void;
    protected isHidden(): boolean;
    toggle(hidden: boolean): void;
    /**
     * How far the reader scrolled since the last update, leaving out what the
     * post stream scrolled to keep their place, and iOS's bounce at either end.
     */
    protected readerDelta(top: number): number;
    /**
     * Whether the page is still within the row's height of its top, where hiding
     * the row would leave a gap. A custom header can come before the app.
     */
    protected isAtTop(): boolean;
    protected isLocked(): boolean;
    protected isJumping(): boolean;
}
