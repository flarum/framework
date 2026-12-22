import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import type Mithril from 'mithril';
import { atBottom, newLinesBelow } from '../logFollow';

export interface RunLogAttrs extends ComponentAttrs {
  lines: string[];
  open: boolean;
}

/**
 * Follows the newest line until the reader scrolls up. Opens on a failure,
 * where the log is the evidence.
 */
export default class RunLog extends Component<RunLogAttrs> {
  protected box: HTMLElement | null = null;
  protected resized: ResizeObserver | null = null;
  protected following = true;
  /** Lines in the log when the reader scrolled up. */
  protected seen = 0;
  /** Whether lines are out of sight below, for the fade. */
  protected more = false;

  oncreate(vnode: Mithril.VnodeDOM<RunLogAttrs, this>) {
    super.oncreate(vnode);
    this.box = vnode.dom.querySelector('ol');

    // A resize wraps or unwraps lines without a scroll event, and a finished run has no poll left to redraw.
    if (this.box && typeof ResizeObserver !== 'undefined') {
      this.resized = new ResizeObserver(() => this.settle());
      this.resized.observe(this.box);
    }

    this.settle();
  }

  onupdate(vnode: Mithril.VnodeDOM<RunLogAttrs, this>) {
    super.onupdate(vnode);
    this.settle();
  }

  onremove(vnode: Mithril.VnodeDOM<RunLogAttrs, this>) {
    super.onremove(vnode);
    this.resized?.disconnect();
    this.resized = null;
  }

  view() {
    const lines = this.attrs.lines;
    const fresh = newLinesBelow(this.following, this.seen, lines.length);

    return (
      <details className="ExtensionManager-details" open={this.attrs.open} ontoggle={() => this.settle()}>
        <summary>{app.translator.trans('flarum-extension-manager.admin.run.details')}</summary>
        <div className={'ExtensionManager-logBox' + (this.more ? ' ExtensionManager-logBox--more' : '')}>
          {/* Focusable, so it scrolls from the keyboard and can take focus back from the button below. */}
          <ol
            className="ExtensionManager-log"
            tabindex="0"
            aria-label={app.translator.trans('flarum-extension-manager.admin.run.log_label', {}, true)}
            onscroll={(e: Event) => this.scrolled(e)}
          >
            {lines.map((line, i) => (
              <li key={i}>{line}</li>
            ))}
          </ol>
          {fresh ? (
            <Button className="Button Button--primary ExtensionManager-logNew" onclick={() => this.follow()}>
              {app.translator.trans('flarum-extension-manager.admin.run.new_lines')}
            </Button>
          ) : null}
        </div>
      </details>
    );
  }

  protected scrolled(e: Event & { redraw?: boolean }) {
    e.redraw = false;
    if (!this.box) return;

    const bottom = atBottom(this.box);
    const more = !bottom;

    if (bottom === this.following && more === this.more) return;
    if (!bottom && this.following) this.seen = this.attrs.lines.length;
    this.following = bottom;
    this.more = more;
    e.redraw = true;
  }

  // The button goes away when pressed, so focus moves to the log rather than dropping to the page.
  protected follow() {
    this.following = true;
    this.more = false;
    if (!this.box) return;
    this.box.scrollTop = this.box.scrollHeight;
    this.box.focus({ preventScroll: true });
  }

  protected settle() {
    const box = this.box;
    if (!box || !box.clientHeight) return;

    if (this.following) {
      box.scrollTop = box.scrollHeight;
      return;
    }

    // Paused, but everything now fits (a wider box): nothing is below, so follow again.
    const bottom = atBottom(box);
    if (bottom) this.following = true;

    if (bottom || this.more !== !bottom) {
      this.more = !bottom;
      m.redraw();
    }
  }
}
