import Component, { ComponentAttrs } from '../Component';
import Dropdown from './Dropdown';
import listItems, { ModdedChildrenWithItemName } from '../helpers/listItems';
import classList from '../utils/classList';
import countItemsThatFit from '../utils/countItemsThatFit';
import extractText from '../utils/extractText';
import app from '../app';
import type Mithril from 'mithril';

export interface IOverflowingListAttrs extends ComponentAttrs {
  /** The items to lay out, as returned by `ItemList.toArray()`. */
  items: ModdedChildrenWithItemName[];
  /** A class name to apply to the list element. */
  className?: string;
  /** The label used to describe the overflow menu to assistive readers. */
  accessibleToggleLabel?: string;
}

/**
 * Lays out a list of items on a single row, moving those that do not fit into
 * a dropdown at the end of the row.
 *
 * The list is rendered in full and measured after each paint, so item widths
 * come from the real laid-out DOM rather than an estimate. That keeps the
 * result correct whatever an item happens to contain — an icon, a long label,
 * a translated string, or something an extension added.
 */
export default class OverflowingList extends Component<IOverflowingListAttrs> {
  /**
   * How many leading items are shown in the row. `null` means "not measured
   * yet", during which everything renders so the widths can be read.
   */
  protected visibleCount: number | null = null;

  /**
   * Width of each item, by index, captured while all of them were on the row.
   * Measuring once and reusing avoids feeding the widths of an already
   * collapsed row back into the next calculation.
   */
  protected itemWidths: number[] = [];

  /**
   * Whether each item took part in the row's layout when `itemWidths` was
   * captured, by index. A theme can hide a header item with `display: none`;
   * such an item generates no box and sits between no gaps, even though it is
   * still in the list being laid out.
   */
  protected itemParticipatesInLayout: boolean[] = [];

  /**
   * The list's own `column-gap`, resolved to its used pixel value while every
   * item was on the row — the same moment `itemWidths` comes from.
   *
   * Resolving it then, rather than parsing the computed style on each pass,
   * is what makes a percentage or `calc()` gap work at all: a computed
   * `column-gap: 5%` is still a percentage, so `parseFloat` reads it as 5px
   * however wide the row is, and `calc(24px + 1%)` parses to nothing at all.
   * It also keeps the value the decision is made with from depending on how
   * wide the row happens to be *after* the last collapse, which a percentage
   * gap would otherwise feed straight back into the next one.
   */
  protected gapWidth = 0;

  protected toggleWidth = 0;

  protected observer?: ResizeObserver;

  protected onWindowResize?: () => void;

  view(vnode: Mithril.Vnode<IOverflowingListAttrs, this>) {
    const items = this.attrs.items || [];
    const count = this.visibleCount ?? items.length;
    const visible = items.slice(0, count);
    const overflowed = items.slice(count);

    return (
      <ul className={classList('OverflowingList', this.attrs.className)}>
        {listItems(visible)}
        {overflowed.length > 0 && (
          <li className="OverflowingList-toggle" itemName="overflow">
            <Dropdown
              className="OverflowingList-dropdown"
              buttonClassName="Button Button--link"
              menuClassName="Dropdown-menu--right"
              icon="fas fa-ellipsis-h"
              // The ellipsis already says "there is more here"; the caret a
              // dropdown adds by default only doubles up on that. An empty
              // string rather than null, since the default is applied with
              // `??=` and would overwrite a nullish value.
              caretIcon=""
              accessibleToggleLabel={
                this.attrs.accessibleToggleLabel ?? extractText(app.translator.trans('core.lib.overflowing_list.toggle_accessible_label'))
              }
            >
              {overflowed}
            </Dropdown>
          </li>
        )}
      </ul>
    );
  }

  oncreate(vnode: Mithril.VnodeDOM<IOverflowingListAttrs, this>) {
    super.oncreate(vnode);

    // Watch the container rather than the row itself. The row's own width is
    // a *result* of collapsing — observing it would mean reacting to this
    // component's own output and never seeing the space open back up. The
    // container tracks the viewport, and its other children (a logo, the
    // controls opposite) can change width with no resize event of their own.
    //
    // Where there is no ResizeObserver the row still works: it lays out on
    // creation and on window resizes, and only misses changes that resize a
    // sibling without resizing the window.
    if (typeof ResizeObserver !== 'undefined') {
      this.observer = new ResizeObserver(() => this.recalculate());

      const list = this.element as HTMLElement;
      const row = list.parentElement;
      const container = row?.parentElement ?? row ?? list;
      this.observer.observe(container);

      // The siblings are watched as well as the container holding them. They
      // take their space from the same line this row does and can change size
      // without the container changing at all — a search control growing to
      // show an active query, a badge appearing on a button — and the room
      // they give back is room this row should be able to use again.
      if (row) {
        Array.from(container.children).forEach((child) => {
          if (child !== row) this.observer!.observe(child);
        });
      }
    }

    // Sibling controls can change width without the container resizing at all
    // — a label dropping at a breakpoint, a badge appearing. Nothing reports
    // that, so the row also re-checks on viewport changes.
    this.onWindowResize = () => this.recalculate();
    window.addEventListener('resize', this.onWindowResize);
    window.addEventListener('orientationchange', this.onWindowResize);

    this.recalculate();
  }

  onupdate(vnode: Mithril.VnodeDOM<IOverflowingListAttrs, this>) {
    super.onupdate(vnode);

    this.recalculate();
  }

  onremove(vnode: Mithril.VnodeDOM<IOverflowingListAttrs, this>) {
    super.onremove(vnode);

    this.observer?.disconnect();

    if (this.onWindowResize) {
      window.removeEventListener('resize', this.onWindowResize);
      window.removeEventListener('orientationchange', this.onWindowResize);
    }
  }

  /**
   * Work out how many items fit, and redraw if that has changed.
   */
  protected recalculate(): void {
    const list = this.element as HTMLElement;
    if (!list) return;

    const children = Array.from(list.children) as HTMLElement[];
    const itemCount = (this.attrs.items || []).length;

    // Nothing can be measured before the row is in a document, so leave every
    // item showing until it is.
    if (!list.isConnected) return;

    // Collapsing only makes sense while the items share a single line. In the
    // drawer the same list is laid out as a stack of block-level entries with a
    // whole screen height to grow into, so there is nothing to save and
    // everything should simply render.
    //
    // What decides that is whether the list lays its items out in a row at all,
    // which means the display type: `flex-direction` is reported as `row` on
    // everything, flex container or not, so it cannot answer this on its own.
    const style = getComputedStyle(list);
    const laysOutInARow = (style.display === 'flex' || style.display === 'inline-flex') && style.flexDirection.startsWith('row');

    // A hidden row measures zero, and zero available space would collapse
    // every item. Leave the count alone until it can be measured for real.
    if (!laysOutInARow || !list.clientWidth) {
      if (!laysOutInARow && this.visibleCount !== itemCount) {
        this.visibleCount = itemCount;
        m.redraw();
      }
      return;
    }

    // Widths are read whenever every item is on the row, which is the only
    // time they are all measurable. Re-reading rather than trusting the first
    // measurement matters because what an item is worth changes underneath
    // this: a label hidden at a breakpoint, a font that finishes loading, a
    // count appearing on a badge.
    if (this.visibleCount === null || this.visibleCount === itemCount) {
      const measuredChildren = children.slice(0, itemCount);
      const measured = measuredChildren.map((child) => this.outerWidth(child));
      if (measured.length === itemCount) {
        this.itemWidths = measured;
        this.itemParticipatesInLayout = measuredChildren.map((child) => this.participatesInLayout(child));
        this.gapWidth = this.resolveColumnGap(list, style);
      }
      // Nothing has overflowed, so the toggle is not in the DOM to measure.
      // Reserve a conservative width for it; it is replaced with the real
      // figure as soon as the toggle renders.
      if (!this.toggleWidth) this.toggleWidth = 48;
    } else {
      const toggle = list.querySelector('.OverflowingList-toggle') as HTMLElement | null;
      if (toggle) this.toggleWidth = this.outerWidth(toggle);
    }

    const available = this.availableWidth(list);
    if (!available || this.itemWidths.length !== itemCount) return;

    // Decided from the measured widths and the container's width — never from
    // the row's current width, which is a consequence of the last decision and
    // would turn this into a feedback loop.
    const fits = countItemsThatFit(this.itemWidths, available, this.toggleWidth, this.gapWidth, this.itemParticipatesInLayout);

    if (fits !== this.visibleCount) {
      this.visibleCount = fits;
      m.redraw();
    }
  }

  /**
   * How much room the row could occupy, rather than how much it currently
   * does.
   *
   * The list sits in a flex parent that shrink-wraps its contents, so once
   * items have been collapsed the element reports the narrower width it took
   * *because* of the collapse. Measuring that would be circular — the row
   * could never grow back. What matters is the gap to whatever sits beside it.
   */
  protected availableWidth(list: HTMLElement): number {
    const parent = list.parentElement;
    if (!parent) return list.clientWidth;

    const container = parent.parentElement;
    if (!container) return parent.clientWidth;

    const parentBox = parent.getBoundingClientRect();
    const containerStyle = getComputedStyle(container);
    const containerBox = container.getBoundingClientRect();

    // Start from the container's inner edge, then walk the siblings and take
    // out whatever they occupy along with the gaps between them.
    let free = containerBox.width - parseFloat(containerStyle.paddingLeft || '0') - parseFloat(containerStyle.paddingRight || '0');

    // The container's gap gets the same used-value treatment as the list's
    // own, for the same reason: a percentage or `calc()` gap does not parse
    // to pixels. A sibling hidden with `display: none` generates no box, so
    // it takes no width and — the part that matters here — no gap either.
    const gap = this.resolveColumnGap(container, containerStyle);
    let siblings = 0;

    Array.from(container.children).forEach((child) => {
      if (child === parent) return;
      if (!this.participatesInLayout(child as HTMLElement)) return;
      siblings++;
      free -= (child as HTMLElement).getBoundingClientRect().width;
    });

    free -= gap * siblings;

    // Anything the row's own parent adds around it — padding, a border, a
    // margin — is not usable by the items themselves.
    free -= parentBox.width - parent.clientWidth;

    return Math.max(0, Math.floor(free));
  }

  /**
   * Whether an element generates a box in its parent's layout. `display:
   * none` is the case that matters: the element is still in the DOM and still
   * carries whatever margins its styles gave it, but it occupies no space and
   * no gap is laid out around it.
   */
  protected participatesInLayout(el: HTMLElement): boolean {
    return getComputedStyle(el).display !== 'none';
  }

  /**
   * A `column-gap` resolved to the pixels the browser actually lays out,
   * rather than to whatever `parseFloat` makes of the computed value.
   *
   * The computed value is not a length once the gap involves a percentage:
   * `column-gap: 5%` computes to `5%` (which parses as 5px, on a row hundreds
   * of pixels wide), and `calc(24px + 1%)` computes to a `calc()` that parses
   * to nothing. Either way the row is compared against too little gap, stays
   * on one line, and overlaps whatever sits beside it.
   *
   * A plain pixel (or unitless zero) gap needs no help. Anything else is
   * resolved the way the browser resolves it: by laying two probe items out
   * in a flex container with the same computed gap and the same content-box
   * width as the element in question — the size a percentage gap is a
   * percentage *of* — and measuring the space between them. That handles
   * percentages, `calc()` and anything else the computed value can contain,
   * without having to parse any of it. The probe is removed before returning,
   * so it never paints.
   */
  protected resolveColumnGap(el: HTMLElement, style: CSSStyleDeclaration): number {
    const computed = (style.columnGap || '').trim();

    if (!computed || computed === 'normal') return 0;

    // Already a length: `24px` from most browsers, `0` from some.
    if (/^-?\d+(?:\.\d+)?(?:px)?$/.test(computed)) {
      return Math.max(0, parseFloat(computed) || 0);
    }

    const doc = el.ownerDocument;
    const body = doc?.body;
    if (!body) return 0;

    const contentWidth = Math.max(0, el.clientWidth - (parseFloat(style.paddingLeft) || 0) - (parseFloat(style.paddingRight) || 0));

    const probe = doc.createElement('div');
    probe.setAttribute('aria-hidden', 'true');
    probe.style.cssText = 'position:absolute;left:0;top:0;visibility:hidden;pointer-events:none;display:flex;margin:0;padding:0;border:0;';
    // `content-box` is the default, but a theme's `* { box-sizing: border-box }`
    // must not shrink the width the percentage is resolved against.
    probe.style.boxSizing = 'content-box';
    probe.style.width = `${contentWidth}px`;
    probe.style.columnGap = computed;
    if (style.direction) probe.style.direction = style.direction;
    // A gap written in `em`s resolves against this element's font size, not
    // the body's, so the probe has to carry the same one.
    if (style.font) probe.style.font = style.font;
    else if (style.fontSize) probe.style.fontSize = style.fontSize;

    for (let i = 0; i < 2; i++) {
      const item = doc.createElement('div');
      item.style.cssText = 'width:1px;height:1px;flex:0 0 1px;margin:0;padding:0;border:0;';
      probe.appendChild(item);
    }

    body.appendChild(probe);

    try {
      const first = probe.children[0].getBoundingClientRect();
      const second = probe.children[1].getBoundingClientRect();
      // Whichever order the row lays them out in (row, row-reverse, RTL), the
      // gap is the space between the two boxes.
      const gap = second.left + second.width / 2 >= first.left + first.width / 2 ? second.left - first.right : first.left - second.right;

      return Number.isFinite(gap) ? Math.max(0, gap) : 0;
    } finally {
      probe.remove();
    }
  }

  protected outerWidth(el: HTMLElement): number {
    const style = getComputedStyle(el);

    return el.getBoundingClientRect().width + parseFloat(style.marginLeft || '0') + parseFloat(style.marginRight || '0');
  }
}
