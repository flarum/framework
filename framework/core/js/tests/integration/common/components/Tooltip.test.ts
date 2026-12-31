import Tooltip, { type TooltipAttrs } from '../../../../src/common/components/Tooltip';
import m from 'mithril';
import { jest } from '@jest/globals';
import app from '../../../../src/common/app';
import { bsTooltip, removeTooltips, tooltipShown, useRealBootstrapTooltips } from '../tooltips';

beforeAll(useRealBootstrapTooltips);

let root: HTMLElement;
let drawer: HTMLElement | undefined;

beforeEach(() => {
  // The forum bootstrap creates the drawer's focus trap before the test adds a
  // #drawer element, so activating it would throw for want of a container;
  // only the drawer's open state matters here.
  jest.spyOn(app.drawer.focusTrap, 'activate').mockImplementation(() => {});
  jest.spyOn(app.drawer.focusTrap, 'deactivate').mockImplementation(() => {});
});

afterEach(() => {
  m.mount(root, null);
  root.remove();
  app.drawer.hide();
  drawer?.remove();
  drawer = undefined;
  (document.activeElement as HTMLElement | null)?.blur();
  removeTooltips();
  jest.restoreAllMocks();
});

function mount(attrs: Partial<TooltipAttrs> | (() => Partial<TooltipAttrs>), parent: Element = document.body): HTMLButtonElement {
  root = document.createElement('div');
  parent.appendChild(root);
  const getAttrs = typeof attrs === 'function' ? attrs : () => attrs;
  m.mount(root, { view: () => m(Tooltip, getAttrs() as TooltipAttrs, m('button', 'Hi')) });

  return root.querySelector('button')!;
}

/** Mounts a tooltip on a control inside the phone drawer. */
function mountInDrawer(attrs: Partial<TooltipAttrs>): HTMLButtonElement {
  drawer = document.createElement('div');
  drawer.id = 'drawer';
  document.body.appendChild(drawer);

  root = document.createElement('div');
  drawer.appendChild(root);
  m.mount(root, { view: () => m(Tooltip, attrs as TooltipAttrs, m('button', 'Hi')) });

  return root.querySelector('button')!;
}

describe('Tooltip', () => {
  it('keeps the tooltip text and accessible name independent', () => {
    const attrs = { text: 'Notifications', ariaLabel: 'View notifications' };
    const button = mount(attrs);

    expect(button.getAttribute('aria-label')).toBe('View notifications');
    expect(bsTooltip(button).getTitle()).toBe('Notifications');

    attrs.ariaLabel = 'View unread notifications';
    m.redraw.sync();

    expect(button.getAttribute('aria-label')).toBe('View unread notifications');
    expect(bsTooltip(button).getTitle()).toBe('Notifications');
  });

  it('shows on hover once tooltipVisible changes from a boolean to undefined, on the same element', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello', tooltipVisible: false };
    const button = mount(attrs);
    expect(bsTooltip(button).options.trigger).toBe('manual');

    attrs.tooltipVisible = undefined;
    m.redraw.sync();

    expect(root.querySelector('button')).toBe(button);
    expect(bsTooltip(button).options.trigger).toBe('hover focus');

    $(button).trigger('mouseenter');
    expect(tooltipShown()).toBe(true);
  });

  it('returns to manual control when tooltipVisible changes from undefined to a boolean', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello' };
    const button = mount(attrs);
    expect(bsTooltip(button).options.trigger).toBe('hover focus');

    attrs.tooltipVisible = true;
    m.redraw.sync();

    expect(bsTooltip(button).options.trigger).toBe('manual');
    expect(tooltipShown()).toBe(true);

    attrs.tooltipVisible = false;
    m.redraw.sync();

    expect(tooltipShown()).toBe(false);
  });

  it('applies a changed showOnFocus', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello' };
    const button = mount(attrs);

    attrs.showOnFocus = false;
    m.redraw.sync();

    expect(bsTooltip(button).options.trigger).toBe('hover');
  });

  it('hides when the control is activated, so a tap does not leave it up', () => {
    const attrs = { text: 'Hello' };
    const button = mount(attrs);

    // A tap reaches the control as a hover, a focus and then a click, so the
    // tooltip is already showing by the time the button is activated.
    button.dispatchEvent(new Event('touchstart', { bubbles: true }));
    $(button).trigger('mouseenter');
    button.focus();
    expect(tooltipShown()).toBe(true);

    button.dispatchEvent(new MouseEvent('click', { bubbles: true, detail: 1 }));

    expect(tooltipShown()).toBe(false);
  });

  it('leaves the tooltip up when the control is activated from the keyboard', () => {
    const attrs = { text: 'Hello' };
    const button = mount(attrs);

    button.focus();
    expect(tooltipShown()).toBe(true);

    // Enter and Space produce a click with no pointer detail. Bootstrap does
    // not fire `focusin` again while the element keeps focus, so hiding here
    // would take the tooltip away from the keyboard user for good.
    button.dispatchEvent(new MouseEvent('click', { bubbles: true, detail: 0 }));
    expect(tooltipShown()).toBe(true);

    // It still behaves like a hover/focus tooltip afterwards.
    button.blur();
    expect(tooltipShown()).toBe(false);
    button.focus();
    expect(tooltipShown()).toBe(true);
  });

  it('hides a tooltip when a tap turns into a scroll', () => {
    const button = mount({ text: 'Hello' });

    button.dispatchEvent(new Event('touchstart', { bubbles: true }));
    $(button).trigger('mouseenter');
    expect(tooltipShown()).toBe(true);

    button.dispatchEvent(new Event('touchmove', { bubbles: true }));

    expect(tooltipShown()).toBe(false);
  });

  it('hides a tooltip when the browser takes over a touch gesture', () => {
    const button = mount({ text: 'Hello' });

    button.dispatchEvent(new Event('touchstart', { bubbles: true }));
    $(button).trigger('mouseenter');
    expect(tooltipShown()).toBe(true);

    button.dispatchEvent(new Event('pointercancel', { bubbles: true }));

    expect(tooltipShown()).toBe(false);
  });

  it('hides a tooltip on a touch long press', () => {
    const button = mount({ text: 'Hello' });

    button.dispatchEvent(new Event('touchstart', { bubbles: true }));
    $(button).trigger('mouseenter');
    expect(tooltipShown()).toBe(true);

    button.dispatchEvent(new Event('contextmenu', { bubbles: true }));

    expect(tooltipShown()).toBe(false);
  });

  it('keeps a manually shown tooltip shown when it is rebuilt for a new position', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello', tooltipVisible: true };
    const button = mount(attrs);
    expect(tooltipShown()).toBe(true);

    attrs.position = 'bottom';
    m.redraw.sync();

    expect(bsTooltip(button).options.placement).toBe('bottom');
    expect(tooltipShown()).toBe(true);
  });

  it('shows no tooltip when the text becomes empty', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello' };
    const button = mount(attrs);

    attrs.text = '';
    m.redraw.sync();

    expect(bsTooltip(button).getTitle()).toBeFalsy();
    expect(button.hasAttribute('aria-label')).toBe(false);

    $(button).trigger('mouseenter');
    expect(tooltipShown()).toBe(false);

    attrs.text = 'Back again';
    m.redraw.sync();

    expect(bsTooltip(button).getTitle()).toBe('Back again');
    expect(button.getAttribute('aria-label')).toBe('Back again');
  });

  it('hides a manually shown tooltip when the text becomes empty, and shows it when text returns', async () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello', tooltipVisible: true };
    mount(attrs);
    expect(tooltipShown()).toBe(true);

    attrs.text = '';
    m.redraw.sync();

    expect(tooltipShown()).toBe(false);

    attrs.text = 'Back again';
    m.redraw.sync();

    expect(tooltipShown()).toBe(true);
    expect($('.tooltip.in .tooltip-inner').text()).toBe('Back again');

    // Past the fade, so a pending hide would have detached it by now.
    await new Promise((resolve) => setTimeout(resolve, 200));
    expect(tooltipShown()).toBe(true);
  });

  it('shows a manually visible tooltip once it gets text', () => {
    const attrs: Partial<TooltipAttrs> = { text: '', tooltipVisible: true };
    mount(attrs);
    expect(tooltipShown()).toBe(false);

    attrs.text = 'Hello';
    m.redraw.sync();

    expect(tooltipShown()).toBe(true);
  });

  it('keeps a hovered or focused tooltip shown when it is rebuilt for a new position', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello' };
    const button = mount(attrs);

    button.focus();
    expect(tooltipShown()).toBe(true);

    attrs.position = 'bottom';
    m.redraw.sync();

    expect(bsTooltip(button).options.placement).toBe('bottom');
    expect(tooltipShown()).toBe(true);

    button.blur();
    expect(tooltipShown()).toBe(false);
  });

  it('does not show a hovered tooltip early when it is rebuilt during its show delay', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello', delay: 1000 };
    const button = mount(attrs);

    button.focus();
    expect(tooltipShown()).toBe(false);

    attrs.position = 'bottom';
    m.redraw.sync();

    expect(tooltipShown()).toBe(false);
  });

  it('does not show again a tooltip that other code hid', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello' };
    const button = mount(attrs);

    button.focus();
    bsTooltip(button).hide();
    expect(tooltipShown()).toBe(false);

    attrs.position = 'bottom';
    m.redraw.sync();

    expect(tooltipShown()).toBe(false);
  });

  it('hides a tooltip appended to the body when the page scrolls', () => {
    const button = mount({ text: 'Hello', container: 'body' });

    $(button).trigger('mouseenter');
    expect(tooltipShown()).toBe(true);

    // Bootstrap positions the tip against the page when it opens, so on a
    // fixed header it would otherwise stay behind as the page scrolls.
    window.dispatchEvent(new Event('scroll'));

    expect(tooltipShown()).toBe(false);
  });

  it('leaves a tooltip beside its control alone when the page scrolls', () => {
    const button = mount({ text: 'Hello' });

    $(button).trigger('mouseenter');
    expect(tooltipShown()).toBe(true);

    window.dispatchEvent(new Event('scroll'));

    expect(tooltipShown()).toBe(true);
  });

  it('keeps a container tooltip up when focus scrolls its control into view', () => {
    const button = mount({ text: 'Hello', container: 'body' });

    // A focus that scrolls the page is not the page moving under the pointer.
    button.focus();
    window.dispatchEvent(new Event('scroll'));

    expect(tooltipShown()).toBe(true);
  });

  it('hides a container tooltip when the page is scrolled from the keyboard', () => {
    const button = mount({ text: 'Hello', container: 'body' });

    button.focus();
    expect(tooltipShown()).toBe(true);

    // Page Down, the arrow keys and Space move the page with no pointer
    // activity at all, so the tooltip has to go even though it only just
    // appeared for the focus.
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'PageDown' }));
    window.dispatchEvent(new Event('scroll'));

    expect(tooltipShown()).toBe(false);
  });

  it('hides a container tooltip when the page is scrolled by its scrollbar after the focus', () => {
    const now = jest.spyOn(Date, 'now').mockReturnValue(1_000_000);
    const button = mount({ text: 'Hello', container: 'body' });

    button.focus();
    expect(tooltipShown()).toBe(true);

    // A scrollbar drag produces no pointer activity that reaches the page, so
    // only the time since the focus can tell it from the focus scroll.
    now.mockReturnValue(1_000_000 + 1000);
    window.dispatchEvent(new Event('scroll'));

    expect(tooltipShown()).toBe(false);
  });

  it('watches for scrolling only while a container tooltip is showing', async () => {
    const add = jest.spyOn(window, 'addEventListener');
    const remove = jest.spyOn(window, 'removeEventListener');
    const scrollAdds = () => add.mock.calls.filter(([type]) => type === 'scroll').length;
    const scrollRemoves = () => remove.mock.calls.filter(([type]) => type === 'scroll').length;

    const button = mount({ text: 'Hello', container: 'body' });

    expect(scrollAdds()).toBe(0);

    $(button).trigger('mouseenter');
    expect(tooltipShown()).toBe(true);
    expect(scrollAdds()).toBe(1);

    $(button).trigger('mouseleave');

    // The listener goes away once the tip has finished fading out.
    await new Promise((resolve) => setTimeout(resolve, 200));

    expect(scrollRemoves()).toBe(1);
  });

  it('does not watch for scrolling for a tooltip beside its control', () => {
    const add = jest.spyOn(window, 'addEventListener');
    const button = mount({ text: 'Hello' });

    $(button).trigger('mouseenter');
    expect(tooltipShown()).toBe(true);

    expect(add.mock.calls.filter(([type]) => type === 'scroll')).toHaveLength(0);
  });

  it('applies changed html and container options', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello' };
    const button = mount(attrs);

    attrs.html = true;
    attrs.container = 'body';
    m.redraw.sync();

    expect(bsTooltip(button).options.html).toBe(true);
    expect(bsTooltip(button).options.container).toBe('body');
  });

  it('only ever inserts cleaned HTML when the text changes while it is shown', () => {
    const attrs: Partial<TooltipAttrs> = { text: '<b>one</b>', html: true, tooltipVisible: true };
    mount(attrs);

    const observer = new MutationObserver(() => {});
    observer.observe($('.tooltip-inner')[0], { childList: true });

    attrs.text = '<b data-extra="1">two</b>';
    m.redraw.sync();

    const inserted = observer.takeRecords().flatMap((record) => Array.from(record.addedNodes));
    expect(inserted.map((node) => (node as Element).outerHTML)).toEqual(['<b>two</b>']);
  });

  it('shows new text when the text and an option change in the same redraw', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello', tooltipVisible: true };
    mount(attrs);

    attrs.text = 'Goodbye';
    attrs.position = 'bottom';
    m.redraw.sync();

    expect($('.tooltip.in .tooltip-inner').text()).toBe('Goodbye');
  });

  it('keeps a manually shown tooltip shown when it switches to hover/focus while focused', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello', tooltipVisible: true };
    const button = mount(attrs);
    button.focus();
    expect(tooltipShown()).toBe(true);

    attrs.tooltipVisible = undefined;
    m.redraw.sync();

    expect(tooltipShown()).toBe(true);

    button.blur();
    expect(tooltipShown()).toBe(false);
  });

  it('hides a manually shown tooltip when it switches to hover/focus while not hovered or focused', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello', tooltipVisible: true };
    mount(attrs);
    expect(tooltipShown()).toBe(true);

    attrs.tooltipVisible = undefined;
    m.redraw.sync();

    expect(tooltipShown()).toBe(false);
  });

  it('does not throw when rebuilt while fading in', async () => {
    const errors: string[] = [];
    const onError = (e: ErrorEvent) => errors.push(String(e.message));
    window.addEventListener('error', onError);

    const attrs: Partial<TooltipAttrs> = { text: 'Hello', tooltipVisible: true };
    mount(attrs);
    expect($('.tooltip').hasClass('fade')).toBe(true);

    attrs.tooltipVisible = undefined;
    m.redraw.sync();

    await new Promise((resolve) => setTimeout(resolve, 200));
    window.removeEventListener('error', onError);

    expect(errors).toEqual([]);
  });

  it('is not rebuilt on every redraw when given an object delay', () => {
    const button = mount(() => ({ text: 'Hello', delay: { show: 0, hide: 0 } as any }));
    const tooltip = bsTooltip(button);

    $(button).trigger('mouseenter');
    m.redraw.sync();

    expect(bsTooltip(button) === tooltip).toBe(true);
    expect(tooltipShown()).toBe(true);
  });
});

describe('Tooltip in the phone drawer', () => {
  it('shows no tooltip while the drawer is open, and shows it once the drawer closes', () => {
    const button = mountInDrawer({ text: 'Hello' });

    app.drawer.show();

    // The drawer stacks the controls in a narrow column, with their labels
    // already visible; a tooltip would cover the row below.
    $(button).trigger('mouseenter');
    expect(tooltipShown()).toBe(false);

    // The control keeps its tooltip, without a redraw.
    app.drawer.hide();
    $(button).trigger('mouseleave');
    $(button).trigger('mouseenter');
    expect($('.tooltip.in .tooltip-inner').text()).toBe('Hello');
  });

  it('shows the tooltip again after the drawer closes, even if the control keeps focus', () => {
    const button = mountInDrawer({ text: 'Hello' });

    app.drawer.show();

    // A click reaches the control as a hover and then a focus.
    $(button).trigger('mouseenter');
    button.focus();
    expect(tooltipShown()).toBe(false);

    app.drawer.hide();

    // The pointer leaves while the control keeps focus, so the hover state
    // that was recorded while the show was cancelled has to be cleared too.
    $(button).trigger('mouseleave');
    $(button).trigger('mouseenter');

    expect(tooltipShown()).toBe(true);
  });

  it('leaves a manually controlled tooltip alone while the drawer is open', () => {
    const attrs: Partial<TooltipAttrs> = { text: 'Hello', tooltipVisible: false };
    mountInDrawer(attrs);

    app.drawer.show();

    // The guard only cancels tooltips that Bootstrap shows for a hover or a
    // focus; one the code shows on purpose is the code's to manage.
    attrs.tooltipVisible = true;
    m.redraw.sync();
    expect(tooltipShown()).toBe(true);

    attrs.tooltipVisible = false;
    m.redraw.sync();
    expect(tooltipShown()).toBe(false);
  });

  it('lets a manually shown tooltip nested in a drawer control open', () => {
    drawer = document.createElement('div');
    drawer.id = 'drawer';
    document.body.appendChild(drawer);

    root = document.createElement('div');
    drawer.appendChild(root);

    const innerAttrs: Partial<TooltipAttrs> = { text: 'Inner', tooltipVisible: false };
    m.mount(root, {
      view: () => m(Tooltip, { text: 'Outer' } as TooltipAttrs, m('div', m(Tooltip, innerAttrs as TooltipAttrs, m('button', 'Hi')))),
    });

    app.drawer.show();

    // `show.bs.tooltip` bubbles from the inner control to the outer tooltip's
    // handler, which must not cancel a tooltip it does not control.
    innerAttrs.tooltipVisible = true;
    m.redraw.sync();

    expect($('.tooltip.in .tooltip-inner').text()).toBe('Inner');
  });

  it('leaves tooltips outside the drawer alone while the drawer is open', () => {
    // Inside #app, where a guard keyed on the app rather than on the drawer
    // would wrongly catch it, but outside #drawer.
    const button = mount({ text: 'Hello' }, document.getElementById('content')!);

    app.drawer.show();

    $(button).trigger('mouseenter');
    expect(tooltipShown()).toBe(true);
  });
});
