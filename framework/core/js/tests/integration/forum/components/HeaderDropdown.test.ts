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

beforeAll(async () => {
  await useRealBootstrapTooltips();
  // The forum loads Bootstrap's dropdown plugin, whose document-level click
  // handler opens any dropdown whose toggle is clicked.
  await import('bootstrap/js/dropdown');
});

let root: HTMLElement | undefined;
let drawer: HTMLElement | undefined;

beforeEach(() => {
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

test('opens its page from the phone drawer without leaving the dropdown open', () => {
  drawer = document.createElement('div');
  drawer.id = 'drawer';
  document.body.appendChild(drawer);

  root = document.createElement('div');
  drawer.appendChild(root);
  const load = jest.fn();
  m.mount(root, { view: () => m(TestHeaderDropdown, { label: 'Notifications', state: { load } }) });

  app.drawer.show();

  goToRoute.mockClear();
  root.querySelector<HTMLElement>('button.Dropdown-toggle')!.click();

  expect(goToRoute).toHaveBeenCalledTimes(1);
  expect(load).not.toHaveBeenCalled();

  // The drawer closes on the route change, but a dropdown left open would be
  // the first thing shown when it opens again: on phones an open dropdown is
  // a sheet over everything, drawer included.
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
