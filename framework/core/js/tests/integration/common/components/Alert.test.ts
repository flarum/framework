import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import Alert, { type AlertAttrs } from '../../../../src/common/components/Alert';
import ItemList from '../../../../src/common/utils/ItemList';
import m from 'mithril';
import type Mithril from 'mithril';
import mq from 'mithril-query';
import { jest } from '@jest/globals';

beforeAll(() => bootstrapForum());

describe('Alert displays as expected', () => {
  it('should display alert messages with an icon', () => {
    const alert = mq(m(Alert, { type: 'error' }, 'Shoot!'));
    expect(alert).toContainRaw('Shoot!');
    expect(alert).toHaveElement('i.icon');
  });

  it('should display alert messages with a custom icon when using a title', () => {
    const alert = mq(Alert, { type: 'error', icon: 'fas fa-users', title: 'Woops..' });
    expect(alert).toContainRaw('Woops..');
    expect(alert).toHaveElement('i.fas.fa-users');
  });

  it('should display alert messages with a title', () => {
    const alert = mq(m(Alert, { type: 'error', title: 'Error Title' }, 'Shoot!'));
    expect(alert).toContainRaw('Shoot!');
    expect(alert).toContainRaw('Error Title');
    expect(alert).toHaveElement('.Alert-title');
  });

  it('should display alert messages with custom controls', () => {
    const alert = mq(Alert, { type: 'error', controls: [m('button', { className: 'Button--test' }, 'Click me!')] });
    expect(alert).toHaveElement('button.Button--test');
  });
});

describe('Alert is dismissible', () => {
  it('should show dismiss button', function () {
    const alert = mq(m(Alert, { dismissible: true }, 'Shoot!'));
    expect(alert).toHaveElement('button.Alert-dismiss');
  });

  it('should call ondismiss when dismiss button is clicked', function () {
    const ondismiss = jest.fn();
    const alert = mq(Alert, { dismissible: true, ondismiss });
    alert.click('.Alert-dismiss');
    expect(ondismiss).toHaveBeenCalled();
  });

  it('should not be dismissible if not chosen', function () {
    const alert = mq(Alert, { type: 'error', dismissible: false });
    expect(alert).not.toHaveElement('button.Alert-dismiss');
  });
});

describe('Alert renders its controls beside the dismiss button', () => {
  const button = (name: string, attrs = {}) => m('button', { className: `Button--${name}`, ...attrs }, name);

  const itemList = (...names: string[]) => {
    const items = new ItemList<Mithril.Children>();
    names.forEach((name) => items.add(name, button(name)));
    return items.toArray();
  };

  const mount = (attrs: AlertAttrs) => {
    const root = document.createElement('div');
    const render = (attrs: AlertAttrs) => m.render(root, m(Alert, attrs, 'Shoot!'));
    render(attrs);

    return { root, render };
  };

  const controls = (root: HTMLElement) =>
    Array.from(root.querySelectorAll('.Alert-controls > li')).map((li) => (li.querySelector('.Alert-dismiss') ? 'dismiss' : li.textContent));

  it.each<[string, () => Mithril.Children]>([
    ['plain vnodes', () => [button('a'), button('b')]],
    ['an ItemList', () => itemList('a', 'b')],
    ['vnodes with keys of their own', () => [button('a', { key: 'a' }), button('b', { key: 'b' })]],
  ])('accepts %s', (_, make) => {
    expect(controls(mount({ controls: make() }).root)).toEqual(['a', 'b', 'dismiss']);
    expect(controls(mount({ controls: make(), dismissible: false }).root)).toEqual(['a', 'b']);
  });

  it.each<[string, Mithril.Children]>([
    ['text', 'Read this'],
    ['a single vnode', m('span', 'Read this')],
  ])('accepts %s', (_, content) => {
    expect(controls(mount({ controls: content }).root)).toEqual(['Read this', 'dismiss']);
  });

  it('only gives item classes to controls from an ItemList', () => {
    const { root } = mount({ controls: itemList('a') });

    expect(Array.from(root.querySelectorAll('.Alert-controls > li')).map((li) => li.className)).toEqual(['item-a', '']);
  });

  it('keeps the dismiss button in place when the controls change', () => {
    const { root, render } = mount({ controls: itemList('a') });
    const dismiss = root.querySelector('.Alert-dismiss');

    render({ controls: itemList('b', 'a') });
    expect(controls(root)).toEqual(['b', 'a', 'dismiss']);

    render({ controls: [button('c')] });
    expect(controls(root)).toEqual(['c', 'dismiss']);

    render({});
    expect(controls(root)).toEqual(['dismiss']);

    render({ controls: itemList('a') });
    expect(controls(root)).toEqual(['a', 'dismiss']);
    expect(root.querySelector('.Alert-dismiss')).toBe(dismiss);
  });

  it('leaves the list of controls empty when there are none', () => {
    const { root } = mount({ dismissible: false });

    // `.Alert-controls:empty` is hidden in CSS, which a stray text node would defeat.
    expect(root.querySelector('.Alert-controls')!.childNodes).toHaveLength(0);
  });
});
