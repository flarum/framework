import app from '../app';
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
  static hideAfter = 10;

  /**
   * How far they scroll up before it comes back. It covers what they scrolled
   * to, so a line or two to reread something doesn't bring it.
   */
  static showAfter = 80;

  /**
   * How long the page is still, in milliseconds, before a movement counts as
   * the start of another scroll.
   */
  static pause = 500;

  protected appElement = document.getElementById('app')!;
  protected scrollListener = new ScrollListener(this.update.bind(this));

  protected page: PageState | null = null;
  protected lastTop = 0;
  protected stream: PostStreamState | null = null;
  protected lastAdjustment = 0;
  protected locked = false;

  protected direction = 0;
  protected pending = 0;
  protected lastMoved = 0;

  // How far the reader has scrolled, and where they were furthest from having
  // the row change: the lowest point while it's hidden, the highest otherwise.
  protected position = 0;
  protected turn = 0;

  start(): void {
    this.scrollListener.start();
    this.scrollListener.update();
  }

  stop(): void {
    this.scrollListener.stop();
    this.page = null;
    this.toggle(false);
  }

  update(top: number = window.scrollY): void {
    const delta = this.readerDelta(top);
    const wasLocked = this.locked;

    this.locked = this.isLocked();

    if (this.page !== app.current || this.isAtTop()) {
      this.page = app.current;
      this.reset();
      this.toggle(false);
    } else if (this.locked || wasLocked || this.isJumping()) {
      // Behind a modal or the composer, iOS moves the page to show a field
      // above the keyboard, and may put it back. A jump lined the post up with
      // the row as it is.
      this.reset();
    } else if (delta) {
      this.track(delta);
    }
  }

  protected track(delta: number): void {
    const now = performance.now();
    const paused = now - this.lastMoved > PhoneTitleRow.pause;
    this.lastMoved = now;

    // Posts loading during a fast fling, or the browser keeping the reader's
    // place when a list changes, can move the page for a single frame. So a
    // movement only counts once the next one goes the same way.
    if (paused || Math.sign(delta) !== this.direction) {
      this.direction = Math.sign(delta);
      this.pending = delta;
      return;
    }

    this.position += this.pending + delta;
    this.pending = 0;

    const hidden = this.isHidden();
    this.turn = hidden ? Math.max(this.turn, this.position) : Math.min(this.turn, this.position);

    if (hidden ? this.turn - this.position > PhoneTitleRow.showAfter : this.position - this.turn > PhoneTitleRow.hideAfter) {
      this.toggle(!hidden);
      this.turn = this.position;
    }
  }

  protected reset(): void {
    this.direction = this.pending = this.position = this.turn = 0;
  }

  protected isHidden(): boolean {
    return this.appElement.classList.contains('titleRowHidden');
  }

  toggle(hidden: boolean): void {
    this.appElement.classList.toggle('titleRowHidden', hidden);
  }

  /**
   * How far the reader scrolled since the last update, leaving out what the
   * post stream scrolled to keep their place, and iOS's bounce at either end.
   */
  protected readerDelta(top: number): number {
    const end = Math.max(0, document.documentElement.scrollHeight - window.innerHeight);
    const position = Math.min(Math.max(top, 0), end);
    const stream: PostStreamState | null = app.current.get('stream') ?? null;
    const adjustment = stream?.scrollAdjustment ?? 0;
    const adjusted = stream === this.stream ? adjustment - this.lastAdjustment : 0;
    const delta = position - this.lastTop - adjusted;

    this.lastTop = position;
    this.stream = stream;
    this.lastAdjustment = adjustment;

    return delta;
  }

  /**
   * Whether the page is still within the row's height of its top, where hiding
   * the row would leave a gap. A custom header can come before the app.
   */
  protected isAtTop(): boolean {
    const row = this.appElement.querySelector<HTMLElement>('#content .App-titleControl');

    return this.appElement.getBoundingClientRect().top >= -(row?.offsetHeight ?? 0);
  }

  protected isLocked(): boolean {
    return getComputedStyle(document.documentElement).overflowY === 'hidden';
  }

  protected isJumping(): boolean {
    return !!this.stream && (this.stream.paused || this.stream.settling);
  }
}
