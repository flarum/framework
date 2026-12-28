import app from '../app';
import type PageState from '../states/PageState';

/**
 * Stops the page from scrolling while something covers it, such as a modal,
 * without moving it. The page is released once everything that locked it has
 * unlocked it.
 */
class PageScrollLock {
  protected holders = new Set<unknown>();
  protected bodyPadding: string | undefined;

  // Called through `this`, so that extensions can still extend the methods.
  protected listeners = {
    touchstart: (e: TouchEvent) => this.onTouchStart(e),
    touchmove: (e: TouchEvent) => this.onTouchMove(e),
    focusin: () => this.onFocusIn(),
    focusout: () => this.onFocusOut(),
    use: (e: Event) => this.onUse(e),
    scroll: () => this.onScroll(),
  };

  protected drag: { x: number; y: number; scrollers: Element[]; hasSlider: boolean } | undefined;

  protected readerScrollTop = 0;
  protected readerPage: PageState | undefined;
  protected keyboardScrollTop: number | undefined;
  protected fieldInUse = false;
  protected restoreTimeout: ReturnType<typeof setTimeout> | undefined;

  lock(holder: unknown): void {
    if (this.holders.has(holder)) return;

    this.holders.add(holder);
    if (this.holders.size > 1) return;

    this.hideOverflow();
    if (this.scrollsRegardless()) this.addListeners();
  }

  unlock(holder: unknown): void {
    if (!this.holders.delete(holder) || this.holders.size) return;

    this.restoreOverflow();
    this.removeListeners();
    this.restoreScroll();
  }

  /**
   * Whether the page is where the keyboard needs it, rather than where the
   * reader left it. It goes back there afterwards.
   */
  movedForKeyboard(): boolean {
    return window.scrollY === this.keyboardScrollTop;
  }

  /**
   * Keeps the reader's place when content is added or removed above it.
   */
  shift(by: number): void {
    this.readerScrollTop += by;
    if (this.keyboardScrollTop !== undefined) this.keyboardScrollTop += by;
  }

  /**
   * Makes where the page is now the reader's place, after taking them there.
   */
  rememberPlace(): void {
    this.readerScrollTop = window.scrollY;
    this.readerPage = app.current;
    this.keyboardScrollTop = undefined;
  }

  protected hideOverflow(): void {
    // Hiding the scrollbar widens the page. Where the browser keeps its space
    // with `scrollbar-gutter` (see scaffolding.less), nothing moves, fixed
    // elements included; padding the body as well would double the gap.
    const gap = window.innerWidth - document.documentElement.clientWidth;

    if (gap > 0 && !this.supports('scrollbar-gutter', 'stable')) {
      this.bodyPadding = document.body.style.paddingRight;
      document.body.style.paddingRight = (parseFloat(getComputedStyle(document.body).paddingRight) || 0) + gap + 'px';
    }

    document.documentElement.classList.add('scrollLocked');
  }

  protected restoreOverflow(): void {
    document.documentElement.classList.remove('scrollLocked');

    if (this.bodyPadding !== undefined) {
      document.body.style.paddingRight = this.bodyPadding;
      this.bodyPadding = undefined;
    }
  }

  /**
   * Browsers on iOS scroll the page despite its hidden overflow while the
   * keyboard is open (https://webkit.org/b/240860) and, before 26.4, while the
   * toolbar is collapsed (https://webkit.org/b/240859). Only they support this
   * property; an iPad's user agent is a Mac's.
   */
  protected scrollsRegardless(): boolean {
    return this.supports('-webkit-touch-callout', 'none');
  }

  protected addListeners(): void {
    this.drag = undefined;
    this.rememberPlace();

    document.addEventListener('touchstart', this.listeners.touchstart, { capture: true, passive: true });
    document.addEventListener('touchmove', this.listeners.touchmove, { capture: true, passive: false });
    document.addEventListener('focusin', this.listeners.focusin);
    document.addEventListener('focusout', this.listeners.focusout);
    document.addEventListener('click', this.listeners.use, true);
    document.addEventListener('keydown', this.listeners.use, true);
    window.addEventListener('scroll', this.listeners.scroll, { passive: true });
    window.visualViewport?.addEventListener('resize', this.listeners.scroll);
  }

  protected removeListeners(): void {
    document.removeEventListener('touchstart', this.listeners.touchstart, true);
    document.removeEventListener('touchmove', this.listeners.touchmove, true);
    document.removeEventListener('focusin', this.listeners.focusin);
    document.removeEventListener('focusout', this.listeners.focusout);
    document.removeEventListener('click', this.listeners.use, true);
    document.removeEventListener('keydown', this.listeners.use, true);
    window.removeEventListener('scroll', this.listeners.scroll);
    window.visualViewport?.removeEventListener('resize', this.listeners.scroll);
  }

  protected onTouchStart(e: TouchEvent): void {
    // The target of a touch inside a web component is the component itself.
    const path = e.composedPath().filter((target): target is Element => target instanceof Element);
    const { clientX: x, clientY: y } = e.touches[0];

    this.drag = {
      x,
      y,
      scrollers: path.filter((element) => !element.contains(document.body)),
      // Stopping the touch would stop the slider as well.
      hasSlider: !!path[0]?.matches('input[type="range"], video, audio'),
    };
  }

  protected onTouchMove(e: TouchEvent): void {
    const zoomed = (window.visualViewport?.scale ?? 1) > 1;

    if (!this.drag || this.drag.hasSlider || e.touches.length !== 1 || zoomed || !e.cancelable) return;

    const { x, y, scrollers } = this.drag;
    const { clientX, clientY } = e.touches[0];

    // A drag past the end of what scrolls here would scroll the page instead.
    if (!scrollers.some((element) => this.canScroll(element, clientX - x, clientY - y))) e.preventDefault();
  }

  // iOS also scrolls the page to show a field above the keyboard, sometimes
  // only at the first letter typed. Scrolling it back before the field is left
  // would put the field behind the keyboard.

  protected onFocusIn(): void {
    clearTimeout(this.restoreTimeout);

    if (!this.movedForKeyboard()) this.rememberPlace();
    if (!this.focusedField()) this.fieldInUse = false;
  }

  protected onFocusOut(): void {
    // A tap on a button ends the focus before its click. Scrolling in between
    // makes iOS click whatever is under the finger by then instead.
    this.restoreTimeout = setTimeout(() => this.restoreScroll());
  }

  // The size of the visual viewport alone doesn't tell that iOS scrolled for a
  // field: it can change after the scroll, and with a hardware keyboard it never
  // does. Neither does the focus: a window can focus its field by itself, which
  // needn't open the keyboard.

  protected onUse(e: Event): void {
    const field = this.focusedField();

    if (this.fieldInUse || !field || !e.composedPath().includes(field)) return;

    if (!this.movedForKeyboard()) this.rememberPlace();
    this.fieldInUse = true;
  }

  protected onScroll(): void {
    // Without a field in focus, something else scrolled the page while the
    // keyboard was still on its way out.
    if (document.activeElement === document.body) return;

    if (window.scrollY === this.readerScrollTop) this.keyboardScrollTop = undefined;
    else if (this.fieldInUse || this.keyboardOpen()) this.keyboardScrollTop = window.scrollY;
  }

  protected keyboardOpen(): boolean {
    const viewport = window.visualViewport;

    return !!viewport && window.innerHeight - viewport.height * viewport.scale > 1;
  }

  protected focusedField(): Element | undefined {
    let element = document.activeElement;

    while (element?.shadowRoot?.activeElement) element = element.shadowRoot.activeElement;

    return element?.matches(':read-write') ? element : undefined;
  }

  protected restoreScroll(): void {
    clearTimeout(this.restoreTimeout);

    // Something else may have scrolled since, or opened another page, which
    // can start at the very position the keyboard had left this one at.
    if (this.movedForKeyboard() && app.current === this.readerPage) {
      window.scrollTo(window.scrollX, this.readerScrollTop);
    }

    this.keyboardScrollTop = undefined;
    this.fieldInUse = false;
  }

  protected canScroll(element: Element, x: number, y: number): boolean {
    const { overflowX, overflowY } = getComputedStyle(element);
    const above = element.scrollTop;
    const below = element.scrollHeight - element.clientHeight - above;
    const sideways = Math.abs(x) > Math.abs(y) && element.scrollWidth > element.clientWidth;

    // A swipe up or down can start out sideways, so that doesn't rule it out.
    return (/auto|scroll/.test(overflowX) && sideways) || (/auto|scroll/.test(overflowY) && ((y >= 0 && above > 0) || (y <= 0 && below >= 1)));
  }

  protected supports(property: string, value: string): boolean {
    return typeof CSS !== 'undefined' && !!CSS.supports?.(property, value);
  }
}

export default new PageScrollLock();
