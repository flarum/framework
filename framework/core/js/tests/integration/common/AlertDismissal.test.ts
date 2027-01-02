import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import m from 'mithril';
import { app } from '../../../src/forum';
import Alert, { type AlertAttrs } from '../../../src/common/components/Alert';
import AlertManager from '../../../src/common/components/AlertManager';
import AlertManagerState from '../../../src/common/states/AlertManagerState';
import { extend } from '../../../src/common/extend';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

let root: HTMLElement;

beforeEach(() => {
  jest.useFakeTimers();
  root = document.body.appendChild(document.createElement('div'));
  m.mount(root, { view: () => m(AlertManager, { state: app.alerts }) });
});

afterEach(() => {
  app.alerts.clear();
  m.mount(root, null);
  root.remove();
  jest.useRealTimers();
});

const shown = () => {
  m.redraw.sync();

  return Array.from(root.querySelectorAll('.Alert-body')).map((body) => body.textContent);
};

const dismissButton = (index: number) => root.querySelectorAll<HTMLElement>('.Alert-dismiss')[index];

test('closing an alert leaves focus in the others', () => {
  const first = app.alerts.show({ type: 'error' }, 'First');
  app.alerts.show({ type: 'error' }, 'Second');
  expect(shown()).toEqual(['First', 'Second']);

  const button = dismissButton(1);
  button.focus();

  app.alerts.dismiss(first);

  expect(shown()).toEqual(['Second']);
  expect(document.activeElement === button).toBe(true);
});

const wait = (ms: number) => jest.advanceTimersByTime(ms);

test('an alert closes after the time it was given', () => {
  app.alerts.show({ type: 'error', dismissAfter: 5000 }, 'Brief');
  expect(shown()).toEqual(['Brief']);

  wait(4999);
  expect(shown()).toEqual(['Brief']);

  wait(1);
  expect(shown()).toEqual([]);
});

test('closing by itself does not count as the user dismissing the alert', () => {
  const ondismiss = jest.fn();
  app.alerts.show({ dismissAfter: 5000, ondismiss }, 'Brief');
  shown();

  wait(5000);

  expect(shown()).toEqual([]);
  expect(ondismiss).not.toHaveBeenCalled();
});

test('the time given is not rendered as an HTML attribute', () => {
  app.alerts.show({ dismissAfter: 5000 }, 'Brief');
  shown();

  expect(root.querySelector('.Alert')!.hasAttribute('dismissafter')).toBe(false);
});

test('a plain success alert closes after 10 seconds', () => {
  app.alerts.show({ type: 'success' }, 'Saved');
  app.alerts.show({ type: 'success', controls: [false, null] }, 'Also saved');
  shown();

  wait(9999);
  expect(shown()).toEqual(['Saved', 'Also saved']);

  wait(1);
  expect(shown()).toEqual([]);
});

test.each<[string, AlertAttrs]>([
  ['has controls', { type: 'success', controls: [m('button', 'View')] }],
  ['has a single control', { type: 'success', controls: m('button', 'View') }],
  ['cannot be dismissed', { type: 'success', dismissible: false }],
  ['asks to stay', { type: 'success', dismissAfter: false }],
  ['is an error', { type: 'error' }],
  ['is a warning', { type: 'warning' }],
  ['has no type', {}],
])('an alert that %s stays until it is dismissed', (_, attrs) => {
  app.alerts.show(attrs, 'Here to stay');
  shown();

  wait(60000);

  expect(shown()).toEqual(['Here to stay']);
});

test('a custom alert component closes only when given a time, as it may draw controls of its own', () => {
  class CustomAlert extends Alert {}

  app.alerts.show(CustomAlert, { type: 'success' }, 'Custom');
  app.alerts.show(CustomAlert, { type: 'success', dismissAfter: 5000 }, 'Custom, timed');
  shown();

  wait(60000);

  expect(shown()).toEqual(['Custom']);
});

test('an extension can give alerts a time by extending `show()`', () => {
  const original = AlertManagerState.prototype.show;

  extend(AlertManagerState.prototype, 'show', function (id) {
    this.getActiveAlerts()[id].attrs.dismissAfter ??= 3000;
  });

  try {
    app.alerts.show({ type: 'error' }, 'Extended');
    shown();
    wait(3000);

    expect(shown()).toEqual([]);
  } finally {
    AlertManagerState.prototype.show = original;
  }
});

const alertElement = () => root.querySelector<HTMLElement>('.AlertManager-alert')!;

const pointer = (type: 'pointerenter' | 'pointerleave') => alertElement().dispatchEvent(new Event(type));

test('the time stands still while the mouse is over the alert, then runs on', () => {
  app.alerts.show({ type: 'success' }, 'Saved');
  shown();

  wait(4000);
  pointer('pointerenter');
  wait(60000);
  expect(shown()).toEqual(['Saved']);

  pointer('pointerleave');
  wait(5999);
  expect(shown()).toEqual(['Saved']);

  wait(1);
  expect(shown()).toEqual([]);
});

test('an alert about to close stays readable for a moment after the mouse leaves', () => {
  app.alerts.show({ type: 'success' }, 'Saved');
  shown();

  wait(9990);
  pointer('pointerenter');
  pointer('pointerleave');

  wait(1999);
  expect(shown()).toEqual(['Saved']);

  wait(1);
  expect(shown()).toEqual([]);
});

test('that moment is never longer than the time the alert was given', () => {
  app.alerts.show({ dismissAfter: 500 }, 'Blink');
  shown();

  pointer('pointerenter');
  pointer('pointerleave');
  wait(500);

  expect(shown()).toEqual([]);
});

/** jsdom matches `:focus-visible` only on elements with `autofocus`, so say whether the browser would. */
const focus = (element: HTMLElement, { visible }: { visible: boolean }) => {
  element.matches = (selector) => (selector === ':focus-visible' ? visible : HTMLElement.prototype.matches.call(element, selector));
  element.focus();
};

test('the time stands still while the alert has keyboard focus', () => {
  app.alerts.show({ type: 'success' }, 'Saved');
  shown();

  focus(dismissButton(0), { visible: true });
  wait(60000);
  expect(shown()).toEqual(['Saved']);

  dismissButton(0).blur();
  wait(10000);
  expect(shown()).toEqual([]);
});

test('focus left behind by a click or a tap does not hold it open', () => {
  app.alerts.show({ type: 'success' }, 'Saved');
  shown();

  focus(dismissButton(0), { visible: false });
  wait(10000);

  expect(shown()).toEqual([]);
});

test('hovering and focusing do not redraw the page', async () => {
  // Mithril redraws on the real `requestAnimationFrame`, which fake timers don't reach.
  jest.useRealTimers();
  const frames = () => new Promise((resolve) => setTimeout(resolve, 50));

  const view = jest.fn(() => null);
  const other = document.createElement('div');
  m.mount(other, { view });

  app.alerts.show({ type: 'success' }, 'Saved');
  shown();
  await frames();
  view.mockClear();

  pointer('pointerenter');
  pointer('pointerleave');
  focus(dismissButton(0), { visible: true });
  dismissButton(0).blur();
  await frames();

  expect(view).not.toHaveBeenCalled();
  m.mount(other, null);
});

describe('in a tab the user is not looking at', () => {
  const setHidden = (hidden: boolean) => {
    Object.defineProperty(document, 'hidden', { value: hidden, configurable: true });
    document.dispatchEvent(new Event('visibilitychange'));
  };

  afterEach(() => {
    delete (document as any).hidden;
  });

  test('the time stands still until they are back', () => {
    app.alerts.show({ type: 'success' }, 'Saved');
    shown();

    setHidden(true);
    wait(60000);
    expect(shown()).toEqual(['Saved']);

    setHidden(false);
    wait(9999);
    expect(shown()).toEqual(['Saved']);

    wait(1);
    expect(shown()).toEqual([]);
  });

  test('an alert shown there has its full time once they are back', () => {
    setHidden(true);
    app.alerts.show({ type: 'success' }, 'Saved');
    shown();
    wait(60000);

    setHidden(false);
    wait(9999);
    expect(shown()).toEqual(['Saved']);

    wait(1);
    expect(shown()).toEqual([]);
  });
});

describe('the confirmation that the connection is back', () => {
  const lose = () => window.dispatchEvent(new Event('offline'));
  const restore = () => window.dispatchEvent(new Event('online'));

  const offline = 'You appear to be offline. Please check your connection and try again.';
  const restored = 'Your connection has been restored.';

  test('closes by itself', () => {
    lose();
    expect(shown()).toEqual([offline]);

    restore();
    expect(shown()).toEqual([restored]);

    wait(10000);
    expect(shown()).toEqual([]);
  });

  test('goes when the connection is lost again', () => {
    lose();
    restore();
    shown();

    lose();
    expect(shown()).toEqual([offline]);

    restore();
    expect(shown()).toEqual([restored]);
  });
});
