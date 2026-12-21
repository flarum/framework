import { jest } from '@jest/globals';
import m from 'mithril';
import mq from 'mithril-query';
import app from '../../../../src/forum/app';
// Imported before HeaderDropdown so the app's component registry is set up
// first, which avoids the circular import with NotificationsDropdown.
import { bsTooltip, removeTooltips, tooltipShown, useRealBootstrapTooltips } from '../../common/tooltips';
import HeaderDropdown from '../../../../src/forum/components/HeaderDropdown';

class TestHeaderDropdown extends HeaderDropdown {
  getUnreadCount() {
    return 1;
  }

  getNewCount() {
    return 1;
  }

  getContent() {
    return null;
  }

  goToRoute() {
    goToRoute();
  }
}

const goToRoute = jest.fn();

beforeAll(useRealBootstrapTooltips);

let root: HTMLElement | undefined;
let drawer: HTMLElement | undefined;

/** Makes the page as narrow as a phone's, where the header is in the drawer. */
function atPhoneWidth() {
  jest.replaceProperty(app.drawer.drawerAvailableMediaQuery, 'matches', true);
}

beforeEach(() => {
  goToRoute.mockClear();

  // The forum bootstrap creates the drawer's focus trap before the test adds a
  // #drawer element, so activating it would throw for want of a container.
  jest.spyOn(app.drawer.focusTrap, 'activate').mockImplementation(() => {});
  jest.spyOn(app.drawer.focusTrap, 'deactivate').mockImplementation(() => {});
});

afterEach(() => {
  if (root) {
    m.mount(root, null);
    root.remove();
    root = undefined;
  }

  // Also runs when an assertion fails, so the drawer cannot leak into the
  // next test.
  app.drawer.hide();
  drawer?.remove();
  drawer = undefined;
  delete (document.documentElement as any).ontouchstart;
  $('.dropdown-backdrop').remove();
  removeTooltips();
  jest.restoreAllMocks();
});

test('keeps the new indicator, accessible name, and click handler with a custom tooltip', () => {
  const load = jest.fn();
  const header = mq(
    m(TestHeaderDropdown, {
      label: 'Notifications',
      accessibleToggleLabel: 'View notifications',
      tooltip: 'Recent notifications',
      state: { load },
    })
  );

  expect(header).toHaveElement('button.Dropdown-toggle.new[aria-label="View notifications"]');

  // The tooltip describes the control, but the button keeps its own accessible
  // name rather than taking the tooltip text.
  const button = header.find('button.Dropdown-toggle')[0] as HTMLElement;
  expect(bsTooltip(button).getTitle()).toBe('Recent notifications');

  header.click('button.Dropdown-toggle');

  expect(load).toHaveBeenCalledTimes(1);
});

test('does not show a tooltip while the phone drawer is open', () => {
  drawer = document.createElement('div');
  drawer.id = 'drawer';
  document.body.appendChild(drawer);

  root = document.createElement('div');
  drawer.appendChild(root);
  m.mount(root, { view: () => m(TestHeaderDropdown, { label: 'Notifications', state: { load: () => {} } }) });

  app.drawer.show();

  // The drawer stacks the controls, and the label on this one is already
  // visible; a tooltip would cover the user menu row below it.
  const button = root.querySelector<HTMLElement>('button.Dropdown-toggle')!;
  $(button).trigger('mouseenter');
  expect(tooltipShown()).toBe(false);

  // The control keeps its tooltip for the header, without a redraw.
  app.drawer.hide();
  $(button).trigger('mouseleave');
  $(button).trigger('mouseenter');
  expect($('.tooltip.in .tooltip-inner').text()).toBe('Notifications');
});

test('opens and loads a dropdown outside the closed drawer at phone width', () => {
  atPhoneWidth();
  root = document.createElement('div');
  document.body.appendChild(root);
  const load = jest.fn();
  m.mount(root, { view: () => m(TestHeaderDropdown, { label: 'Notifications', state: { load } }) });

  root.querySelector<HTMLElement>('button.Dropdown-toggle')!.click();

  expect(root.querySelector('.Dropdown')!.classList.contains('open')).toBe(true);
  expect(load).toHaveBeenCalledTimes(1);
  expect(goToRoute).not.toHaveBeenCalled();
});

test('opens its page from the phone drawer without leaving the dropdown open', () => {
  drawer = document.createElement('div');
  drawer.id = 'drawer';
  document.body.appendChild(drawer);

  root = document.createElement('div');
  drawer.appendChild(root);
  const load = jest.fn();
  m.mount(root, { view: () => m(TestHeaderDropdown, { label: 'Notifications', state: { load } }) });

  app.drawer.show();

  root.querySelector<HTMLElement>('button.Dropdown-toggle')!.click();

  expect(goToRoute).toHaveBeenCalledTimes(1);
  expect(load).not.toHaveBeenCalled();

  // A dropdown left open would be the first thing shown when the drawer opens
  // again: on phones an open dropdown is a sheet over everything, drawer
  // included.
  expect(root.querySelector('.Dropdown')!.classList.contains('open')).toBe(false);
});

test('stays closed from the phone drawer when Bootstrap is bound to the toggle itself', () => {
  drawer = document.createElement('div');
  drawer.id = 'drawer';
  document.body.appendChild(drawer);

  root = document.createElement('div');
  drawer.appendChild(root);
  m.mount(root, { view: () => m(TestHeaderDropdown, { label: 'Notifications', state: { load: () => {} } }) });

  // Closing the dropdown through CloseWatcher calls `.dropdown('toggle')`,
  // which leaves a click handler bound to the button itself rather than to
  // the document, where stopping the click from bubbling can't reach it.
  const button = root.querySelector<HTMLElement>('button.Dropdown-toggle')!;
  ($(button) as any).dropdown();

  app.drawer.show();
  button.click();

  expect(root.querySelector('.Dropdown')!.classList.contains('open')).toBe(false);
  expect(document.querySelector('.dropdown-backdrop')).toBeNull();
});

test('closes the phone drawer even when its page is already open', () => {
  drawer = document.createElement('div');
  drawer.id = 'drawer';
  document.body.appendChild(drawer);

  root = document.createElement('div');
  drawer.appendChild(root);
  m.mount(root, { view: () => m(TestHeaderDropdown, { label: 'Notifications', state: { load: () => {} } }) });

  app.drawer.show();

  // goToRoute is a stub here, as the route would be on its own page: nothing
  // changes route, so nothing else would close the drawer.
  root.querySelector<HTMLElement>('button.Dropdown-toggle')!.click();

  expect(app.drawer.isOpen()).toBe(false);
});

// The keys with which Bootstrap opens a closed dropdown from its own keydown
// handler on the document, by triggering a jQuery click on the toggle. Its
// handler cancels that click, so the browser never clicks the button and the
// component's `onclick` never runs.
const openingKeys: [string, number][] = [
  [' ', 32],
  ['ArrowDown', 40],
  ['ArrowUp', 38],
];

/** Presses a key on an element the way a keyboard does; Bootstrap reads `which`. */
function keydown(element: Element, key: string, which: number) {
  const event = new KeyboardEvent('keydown', { key, which, keyCode: which, bubbles: true, cancelable: true } as KeyboardEventInit);
  element.dispatchEvent(event);

  return event;
}

test.each(openingKeys)('does not open from the phone drawer with %p', (key, which) => {
  drawer = document.createElement('div');
  drawer.id = 'drawer';
  document.body.appendChild(drawer);

  root = document.createElement('div');
  drawer.appendChild(root);
  const load = jest.fn();
  m.mount(root, { view: () => m(TestHeaderDropdown, { label: 'Notifications', state: { load } }) });

  // On touch devices Bootstrap also covers the page with a backdrop while a
  // dropdown is open.
  (document.documentElement as any).ontouchstart = null;

  app.drawer.show();

  const button = root.querySelector<HTMLElement>('button.Dropdown-toggle')!;
  button.focus();
  const event = keydown(button, key, which);

  expect(app.drawer.isOpen()).toBe(true);
  expect(goToRoute).not.toHaveBeenCalled();

  // On phones an open dropdown is a sheet over the drawer.
  expect(root.querySelector('.Dropdown')!.classList.contains('open')).toBe(false);
  expect(document.querySelector('.dropdown-backdrop')).toBeNull();
  expect(load).not.toHaveBeenCalled();

  // Space goes on to click the button when the key comes up, which opens the
  // page as a tap does; cancelling the keydown would stop that. The arrows do
  // nothing, nor scroll the drawer.
  expect(event.defaultPrevented).toBe(key !== ' ');
});

test('opens its page only once and keeps the dropdown closed on Space then Enter in the phone drawer', () => {
  drawer = document.createElement('div');
  drawer.id = 'drawer';
  document.body.appendChild(drawer);

  root = document.createElement('div');
  drawer.appendChild(root);
  const load = jest.fn();
  m.mount(root, { view: () => m(TestHeaderDropdown, { label: 'Notifications', state: { load } }) });

  (document.documentElement as any).ontouchstart = null;

  atPhoneWidth();
  app.drawer.show();

  const button = root.querySelector<HTMLElement>('button.Dropdown-toggle')!;
  button.focus();

  // Space clicks the button when the key comes up, which opens the page and
  // closes the drawer. Enter straight after clicks it again while the drawer
  // is still sliding away, as a quick second tap does.
  keydown(button, ' ', 32);
  button.click();
  keydown(button, 'Enter', 13);
  button.click();

  expect(goToRoute).toHaveBeenCalledTimes(1);
  expect(load).not.toHaveBeenCalled();
  expect(root.querySelector('.Dropdown')!.classList.contains('open')).toBe(false);
  expect(document.querySelector('.dropdown-backdrop')).toBeNull();
});

test.each(openingKeys)('does not open with %p while the phone drawer slides away', (key, which) => {
  drawer = document.createElement('div');
  drawer.id = 'drawer';
  document.body.appendChild(drawer);

  root = document.createElement('div');
  drawer.appendChild(root);
  const load = jest.fn();
  m.mount(root, { view: () => m(TestHeaderDropdown, { label: 'Notifications', state: { load } }) });

  (document.documentElement as any).ontouchstart = null;

  // The drawer has just closed, but the control can still have focus until it
  // has slid out of view.
  atPhoneWidth();

  const button = root.querySelector<HTMLElement>('button.Dropdown-toggle')!;
  button.focus();
  keydown(button, key, which);

  expect(root.querySelector('.Dropdown')!.classList.contains('open')).toBe(false);
  expect(document.querySelector('.dropdown-backdrop')).toBeNull();
  expect(load).not.toHaveBeenCalled();
});

test.each(openingKeys)('loads its list when %p opens it', (key, which) => {
  root = document.createElement('div');
  document.body.appendChild(root);
  const load = jest.fn();
  // Extensions hook onto `onclick` to load lists of their own.
  const onclick = jest.spyOn(TestHeaderDropdown.prototype, 'onclick');
  m.mount(root, { view: () => m(TestHeaderDropdown, { label: 'Notifications', state: { load } }) });

  const button = root.querySelector<HTMLElement>('button.Dropdown-toggle')!;
  button.focus();
  keydown(button, key, which);

  expect(root.querySelector('.Dropdown')!.classList.contains('open')).toBe(true);
  expect(onclick).toHaveBeenCalledTimes(1);
  expect(load).toHaveBeenCalledTimes(1);

  // Arrow Down leaves the dropdown open without reloading the list.
  keydown(button, 'ArrowDown', 40);

  expect(root.querySelector('.Dropdown')!.classList.contains('open')).toBe(true);
  expect(load).toHaveBeenCalledTimes(1);
});
