import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import type Mithril from 'mithril';
import { atBottom, newLinesBelow } from '../logFollow';

export interface RunLogAttrs extends ComponentAttrs {
  lines: string[];
  open: boolean;
}

/**
 * The step-by-step log, for the curious: the phases and the bar above
 * already say what is happening (ClaudiusH, 2026-10-09). Open on a failure,
 * where it is the evidence.
 *
 * The box is shorter than a long update's log, so it follows the newest
 * line while the reader is at the bottom: a full box with new lines landing
 * out of sight looked like a stalled update (ClaudiusH, 2026-12-21).
 * Scrolling up to read stops the following; a fade and a "New
 * lines below" button then say there is more, and the button goes back down
 * and follows again.
 */
export default class RunLog extends Component<RunLogAttrs> {
  private box: HTMLElement | null = null;
  private following = true;
  /** Lines in the log when the reader scrolled up. */
  private seen = 0;
  /** Whether lines are out of sight below, for the fade. */
  private more = false;

  oncreate(vnode: Mithril.VnodeDOM<RunLogAttrs, this>) {
    super.oncreate(vnode);
    this.box = vnode.dom.querySelector('ol');
    this.settle();
  }

  onupdate(vnode: Mithril.VnodeDOM<RunLogAttrs, this>) {
    super.onupdate(vnode);
    this.settle();
  }

  view() {
    const lines = this.attrs.lines;
    const fresh = newLinesBelow(this.following, this.seen, lines.length);

    return (
      <details className="ExtensionManager-details" open={this.attrs.open} ontoggle={() => this.settle()}>
        <summary>{app.translator.trans('flarum-extension-manager.admin.run.details')}</summary>
        <div className={'ExtensionManager-logBox' + (this.more ? ' ExtensionManager-logBox--more' : '')}>
          <ol className="ExtensionManager-log" onscroll={(e: Event) => this.scrolled(e)}>
            {lines.map((line, i) => (
              <li key={i}>{line}</li>
            ))}
          </ol>
          {fresh ? (
            <button type="button" className="Button Button--primary ExtensionManager-logNew" onclick={() => this.follow()}>
              {app.translator.trans('flarum-extension-manager.admin.run.new_lines')}
            </button>
          ) : null}
        </div>
      </details>
    );
  }

  /** A scroll redraws only when it changes what is shown. */
  private scrolled(e: Event & { redraw?: boolean }) {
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

  private follow() {
    this.following = true;
    this.more = false;
    if (this.box) this.box.scrollTop = this.box.scrollHeight;
  }

  /** After a redraw or the box opening: keep the newest line in view, or note what is below. */
  private settle() {
    const box = this.box;
    if (!box || !box.clientHeight) return;

    if (this.following) {
      box.scrollTop = box.scrollHeight;
      return;
    }

    const more = !atBottom(box);
    if (more !== this.more) {
      this.more = more;
      m.redraw();
    }
  }
}
