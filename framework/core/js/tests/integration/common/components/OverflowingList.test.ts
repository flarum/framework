import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import m from 'mithril';
import mq from 'mithril-query';
import OverflowingList from '../../../../src/common/components/OverflowingList';
import Button from '../../../../src/common/components/Button';
import ItemList from '../../../../src/common/utils/ItemList';

beforeAll(() => bootstrapForum());

/**
 * jsdom has no layout engine: every element measures zero and nothing ever
 * overflows. Most of these check the markup either side of that decision: what
 * renders when nothing is collapsed, and what the overflow menu looks like when
 * something is. The measuring tests at the end stub the layout instead.
 */
function items(...labels: string[]) {
  const list = new ItemList();

  labels.forEach((label, i) => list.add(label, m(Button, { className: 'TestItem' }, label), 100 - i));

  return list.toArray();
}

describe('OverflowingList renders its items', () => {
  it('renders every item when nothing has been collapsed', () => {
    const rendered = mq(m(OverflowingList, { items: items('One', 'Two', 'Three') }));

    expect(rendered).toContainRaw('One');
    expect(rendered).toContainRaw('Two');
    expect(rendered).toContainRaw('Three');
  });

  it('shows no overflow toggle when everything fits', () => {
    // Nothing measures anything in jsdom, so nothing overflows — which is the
    // state being asserted.
    const rendered = mq(m(OverflowingList, { items: items('One', 'Two') }));

    expect(rendered).not.toHaveElement('.OverflowingList-toggle');
  });

  it('renders as a list', () => {
    expect(mq(m(OverflowingList, { items: items('One') }))).toHaveElement('ul.OverflowingList');
  });

  it('keeps the class name it is given alongside its own', () => {
    const rendered = mq(m(OverflowingList, { items: items('One'), className: 'Header-controls' }));

    expect(rendered).toHaveElement('ul.OverflowingList.Header-controls');
  });

  it('renders nothing but an empty list when given no items', () => {
    const rendered = mq(m(OverflowingList, { items: [] }));

    expect(rendered).toHaveElement('ul.OverflowingList');
    expect(rendered).not.toHaveElement('.OverflowingList-toggle');
  });

  it('survives being given no items attribute at all', () => {
    expect(() => mq(m(OverflowingList, {} as any))).not.toThrow();
  });
});

describe('OverflowingList overflow menu', () => {
  /**
   * Force a collapsed state. `visibleCount` is what the measuring pass would
   * normally set; setting it directly keeps these independent of the layout.
   */
  function collapsedTo(visible: number, ...labels: string[]) {
    class Collapsed extends OverflowingList {
      protected visibleCount = visible;

      // The measuring pass would immediately undo the count set above.
      protected recalculate() {}
    }

    return mq(m(Collapsed, { items: items(...labels) }));
  }

  it('shows a toggle once something has been collapsed', () => {
    expect(collapsedTo(1, 'One', 'Two', 'Three')).toHaveElement('.OverflowingList-toggle');
  });

  it('keeps the items that fit on the row', () => {
    expect(collapsedTo(1, 'One', 'Two', 'Three')).toContainRaw('One');
  });

  it('moves the rest into the menu rather than dropping them', () => {
    // The whole point of collapsing rather than hiding: nothing disappears.
    const rendered = collapsedTo(1, 'One', 'Two', 'Three');

    expect(rendered).toContainRaw('Two');
    expect(rendered).toContainRaw('Three');
  });

  it('gives the toggle an accessible name', () => {
    expect(collapsedTo(1, 'One', 'Two')).toHaveElement('.OverflowingList-dropdown [aria-label]');
  });

  it('shows no caret beside the ellipsis', () => {
    // The ellipsis already says there is more; a dropdown adds a caret by
    // default, which doubled up on that.
    expect(collapsedTo(1, 'One', 'Two')).not.toHaveElement('.OverflowingList-toggle .Button-caret');
  });

  it('collapses everything when nothing fits', () => {
    const rendered = collapsedTo(0, 'One', 'Two');

    expect(rendered).toHaveElement('.OverflowingList-toggle');
    expect(rendered).toContainRaw('One');
    expect(rendered).toContainRaw('Two');
  });
});

describe('OverflowingList measuring', () => {
  let containerWidth: number;
  let columnGap: string;
  let root: HTMLElement;

  const widthOf = (el: Element) => {
    if (el.classList.contains('OverflowingList-toggle')) return 50;
    if (el.tagName === 'LI') return 100;
    return containerWidth;
  };

  beforeEach(() => {
    const realComputedStyle = window.getComputedStyle.bind(window);

    jest.spyOn(window, 'getComputedStyle').mockImplementation((el, pseudo) => {
      if (!el.classList.contains('OverflowingList')) return realComputedStyle(el, pseudo);

      return { display: 'flex', flexDirection: 'row', columnGap } as CSSStyleDeclaration;
    });
    jest.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
      return { width: widthOf(this) } as DOMRect;
    });
    jest.spyOn(Element.prototype, 'clientWidth', 'get').mockImplementation(function (this: Element) {
      return widthOf(this);
    });

    const container = document.createElement('div');
    root = container.appendChild(document.createElement('div'));
    document.body.appendChild(container);
  });

  afterEach(() => {
    m.mount(root, null);
    root.parentElement!.remove();
    jest.restoreAllMocks();
  });

  function mountIn(width: number, gap: string) {
    containerWidth = width;
    columnGap = gap;
    m.mount(root, { view: () => m(OverflowingList, { items: items('One', 'Two', 'Three', 'Four') }) });
    settle();
  }

  function resizeTo(width: number, gap: string) {
    containerWidth = width;
    columnGap = gap;
    window.dispatchEvent(new Event('resize'));
    settle();
  }

  function settle() {
    for (let i = 0; i < 4; i++) m.redraw.sync();
  }

  const shown = () => root.querySelectorAll('.OverflowingList > li:not(.OverflowingList-toggle)').length;

  it('ignores a gap that is not set', () => {
    mountIn(400, 'normal');
    expect(shown()).toBe(4);

    resizeTo(399, 'normal');
    expect(shown()).toBe(3);
  });

  it('counts the gaps between items', () => {
    mountIn(472, '24px');
    expect(shown()).toBe(4);

    resizeTo(471, '24px');
    expect(shown()).toBe(3);
  });

  it('counts the gap before the toggle', () => {
    // 3 × 100 + 2 × 24, then 24 + 50 for the toggle.
    mountIn(422, '24px');
    expect(shown()).toBe(3);

    resizeTo(421, '24px');
    expect(shown()).toBe(2);
  });

  it('follows a gap that changes while items are collapsed', () => {
    mountIn(380, '8px');
    expect(shown()).toBe(3);

    resizeTo(400, '24px');
    expect(shown()).toBe(2);

    resizeTo(380, '8px');
    expect(shown()).toBe(3);
  });
});
