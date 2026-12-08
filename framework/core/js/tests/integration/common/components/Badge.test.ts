import Badge from '../../../../src/common/components/Badge';
import m from 'mithril';
import mq from 'mithril-query';
import GroupBadge from '../../../../src/common/components/GroupBadge';
import Group from '../../../../src/common/models/Group';
import { bsTooltip, removeTooltips, useRealBootstrapTooltips } from '../tooltips';

beforeAll(useRealBootstrapTooltips);

describe('Badge displays as expected', () => {
  it('renders badge without a tooltip', () => {
    const badge = mq(
      m(Badge, {
        icon: 'fas fa-user',
        type: 'Test',
      })
    );
    expect(badge).toHaveElement('.Badge.Badge--Test');
  });

  it('renders badge with a tooltip', () => {
    const badge = mq(
      m(Badge, {
        icon: 'fas fa-user',
        type: 'Test',
        label: 'Tooltip',
      })
    );
    expect(badge).toHaveElement('.Badge.Badge--Test');
  });

  it('gives a labelled badge the img role, so its label is its accessible name', () => {
    const badge = mq(
      m(Badge, {
        icon: 'fas fa-user',
        type: 'Test',
        label: 'Tooltip',
      })
    );
    expect(badge).toHaveElement('.Badge[role="img"]');
  });

  it('leaves a badge without a label without a role', () => {
    const badge = mq(
      m(Badge, {
        icon: 'fas fa-user',
        type: 'Test',
      })
    );
    expect(badge).not.toHaveElement('.Badge[role]');
  });

  it('keeps a role the caller sets', () => {
    const badge = mq(
      m(Badge, {
        icon: 'fas fa-user',
        type: 'Test',
        label: 'Tooltip',
        role: 'status',
      })
    );
    expect(badge).toHaveElement('.Badge[role="status"]');
  });
});

describe("a badge's tooltip", () => {
  let root: HTMLElement;

  afterEach(() => {
    m.mount(root, null);
    root.remove();
    removeTooltips();
  });

  /** Shows the tooltip of a group's badge mounted in a hero, and returns where it went. */
  function shownIn(attrs: Record<string, unknown>): Element | null {
    root = document.createElement('div');
    root.className = 'Hero';
    document.body.appendChild(root);

    const group = new Group({ type: 'groups', id: '1', attributes: { nameSingular: 'Admin', icon: 'fas fa-wrench' } } as any);
    m.mount(root, { view: () => m(GroupBadge, { group, ...attrs }) });

    const badge = root.querySelector('.Badge')!;
    bsTooltip(badge).show();

    return document.querySelector('.tooltip')!.parentElement;
  }

  it('goes in the container it is given', () => {
    expect(shownIn({ tooltipContainer: 'body' })).toBe(document.body);
    expect(root.querySelector('.Badge')!.hasAttribute('tooltipContainer')).toBe(false);
  });

  it('goes beside the badge by default', () => {
    expect(shownIn({})).toBe(root);
  });
});
