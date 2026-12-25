import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import ColorPreviewInput, { type IColorPreviewInputAttrs } from '../../../../src/common/components/ColorPreviewInput';
import bidi from '../../../../src/common/utils/bidi';
import Stream from '../../../../src/common/utils/Stream';
import m from 'mithril';
import mq from 'mithril-query';
import { jest } from '@jest/globals';

import type Mithril from 'mithril';

beforeAll(() => bootstrapForum());

const pendingRedraw = () => new Promise((resolve) => setTimeout(resolve, 50));

describe('ColorPreviewInput displays as expected', () => {
  it('renders', () => {
    const input = mq(m(ColorPreviewInput, { value: '#000000' }));
    expect(input).toHaveElement('.FormControl');
  });

  it('handles correct values', () => {
    const onchange = jest.fn();
    const input = mq(ColorPreviewInput, { value: '#000000', onchange });

    // @ts-ignore
    input.trigger('input[type=color]', 'blur', { target: {} });
    expect(onchange).toHaveBeenCalledTimes(0);
  });

  it('handles wrong values', () => {
    const onchange = jest.fn();
    const input = mq(ColorPreviewInput, { value: '#fe', onchange });

    // @ts-ignore
    input.trigger('input[type=color]', 'blur', { target: {} });
    expect(onchange).toHaveBeenCalled();
  });

  it('preserves an empty value instead of coercing it to a colour', () => {
    // Clearing the field is a valid "no colour" state and must be saved as an
    // empty string, not turned into #000000 on blur.
    const onchange = jest.fn();
    const input = mq(ColorPreviewInput, { value: '', onchange });

    // @ts-ignore
    input.trigger('input[type=color]', 'blur', { target: {} });

    expect(onchange).not.toHaveBeenCalled();
  });

  it('keeps a deliberately-chosen black (#000000)', () => {
    // The empty-value exemption must not stop a user setting black on purpose:
    // #000000 is a valid colour and blur must leave it untouched.
    const onchange = jest.fn();
    const input = mq(ColorPreviewInput, { value: '#000000', onchange });

    // @ts-ignore
    input.trigger('input[type=color]', 'blur', { target: {} });

    expect(onchange).not.toHaveBeenCalled();
  });
});

describe('ColorPreviewInput saves on Enter what blur would save', () => {
  const field = 'input.FormControl';

  function render(color: Stream<string>) {
    return mq({ view: () => bidi(m(ColorPreviewInput), color) });
  }

  // On Enter, the browser sends `change` and submits before Mithril redraws.
  function trigger(input: ReturnType<typeof mq>, event: string, data = {}) {
    input.trigger(field, event, { bubbles: true, redraw: false, ...data });
  }

  it.each([
    ['corrects an invalid value', '#fe', '#000000'],
    ['expands the 3-digit shorthand in its own case', '#aBC', '#aaBBCC'],
    ['keeps an empty value', '', ''],
  ])('%s', (_, typed, saved) => {
    const color = Stream('#123456');
    const input = render(color);

    input.first(field).value = typed;
    trigger(input, 'input');
    trigger(input, 'keydown', { key: 'Enter' });
    trigger(input, 'change');

    expect(color()).toBe(saved);
  });

  it.each([
    ['another key', { key: 'd' }],
    ['an Enter that commits an IME composition', { key: 'Enter', isComposing: true }],
    ['an Enter that arrives once the IME composition has ended', { key: 'Enter', isComposing: false, keyCode: 229 }],
  ])('leaves the value alone on %s', (_, data) => {
    const color = Stream('#fe');

    trigger(render(color), 'keydown', data);

    expect(color()).toBe('#fe');
  });

  it('does nothing on Enter in the swatch', () => {
    const onchange = jest.fn();
    const input = mq(ColorPreviewInput, { value: '#fe', onchange });

    input.trigger('input[type=color]', 'keydown', { key: 'Enter', bubbles: true });

    expect(onchange).not.toHaveBeenCalled();
  });
});

describe('ColorPreviewInput works with its surroundings', () => {
  let root: HTMLElement;

  beforeEach(() => {
    root = document.body.appendChild(document.createElement('div'));
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
  });

  async function press(key: string, selector = 'input.FormControl') {
    root.querySelector(selector)!.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));
    await pendingRedraw();
  }

  async function leave(selector = 'input.FormControl') {
    root.querySelector(selector)!.dispatchEvent(new FocusEvent('blur'));
    await pendingRedraw();
  }

  it.each([
    ['Enter', 'oninput', () => press('Enter')],
    ['Enter', 'onchange', () => press('Enter')],
    ['leaving the field', 'oninput', leave],
    ['leaving the field', 'onchange', leave],
  ])('saves the corrected colour on %s when the caller only passes value and %s', async (_, handler, finish) => {
    let color = '#123456';
    const save = (event: { target: { value: string } }) => {
      color = event.target.value;
    };
    m.mount(root, { view: () => m(ColorPreviewInput, { value: color, [handler]: save }) });

    const input = root.querySelector<HTMLInputElement>('input.FormControl')!;
    input.value = '#aBC';
    input.dispatchEvent(new Event(handler.slice(2), { bubbles: true }));
    await finish();

    expect(color).toBe('#aaBBCC');
  });

  it('calls onchange with nothing but the corrected colour on Enter', async () => {
    const heard: string[] = [];
    m.mount(root, { view: () => m(ColorPreviewInput, { value: '#12g', onchange: (event) => heard.push(event.target.value) }) });

    await press('Enter');

    expect(heard).toEqual(['#000000']);
  });

  it('corrects the text field on leaving the swatch', async () => {
    const color = Stream('#abc');
    m.mount(root, { view: () => bidi(m(ColorPreviewInput), color) });

    await leave('input[type=color]');

    expect(color()).toBe('#aabbcc');
  });

  it('keeps what is typed when the caller only passes value and onchange', async () => {
    m.mount(root, { view: () => m(ColorPreviewInput, { value: '#123456', onchange: () => {} }) });

    const input = root.querySelector<HTMLInputElement>('input.FormControl')!;
    input.value = '#fe';
    await press('d');

    expect(input.value).toBe('#fe');
  });

  it.each(['Enter', 'd'])('redraws after the onkeydown of an ancestor on %s', async (key) => {
    let pressed = '';
    const onkeydown = (event: KeyboardEvent) => {
      pressed = event.key;
    };
    m.mount(root, { view: () => m('div', { onkeydown }, m('output', pressed), m(ColorPreviewInput, { value: '#123456' })) });

    await press(key);

    expect(root.querySelector('output')!.textContent).toBe(key);
  });

  it('corrects on Enter when the given onkeydown stops the event', async () => {
    const color = Stream('#fe');
    const onkeydown = jest.fn((event: KeyboardEvent) => event.stopImmediatePropagation());
    m.mount(root, { view: () => bidi(m(ColorPreviewInput, { onkeydown }), color) });

    await press('Enter');

    expect(color()).toBe('#000000');
    expect(onkeydown).toHaveBeenCalledTimes(1);
  });

  it('shows the corrected colour in the swatch on Enter', async () => {
    const color = Stream('#abc');
    m.mount(root, { view: () => bidi(m(ColorPreviewInput), color) });

    await press('Enter');

    expect(root.querySelector<HTMLInputElement>('input[type=color]')!.value).toBe('#aabbcc');
  });

  it.each([
    ['corrects on Enter in the text field', '.ColorInput .FormControl', '#000000'],
    ['does nothing on Enter in another input', 'input[name=label]', '#fe'],
  ])('%s when an extension wraps the view', async (_, selector, saved) => {
    class WrappedInput extends ColorPreviewInput {
      view(vnode: Mithril.Vnode<IColorPreviewInputAttrs, this>) {
        return m('div', m('input', { className: 'FormControl', name: 'label' }), super.view(vnode));
      }
    }
    const color = Stream('#fe');
    m.mount(root, { view: () => bidi(m(WrappedInput), color) });

    await press('Enter', selector);

    expect(color()).toBe(saved);
  });

  describe('when an extension hides the text field', () => {
    let hidden: boolean;

    class HideableInput extends ColorPreviewInput {
      view(vnode: Mithril.Vnode<IColorPreviewInputAttrs, this>) {
        const wrapper = super.view(vnode);
        if (hidden) (wrapper.children as Mithril.ChildArray).shift();
        return wrapper;
      }
    }

    it('lets the swatch be left', () => {
      hidden = true;
      const input = mq(HideableInput, { value: '#123456' });

      expect(() => input.trigger('input[type=color]', 'blur', {})).not.toThrow();
    });

    it('corrects on Enter once the field is back', async () => {
      const color = Stream('#fe');
      hidden = false;
      m.mount(root, { view: () => bidi(m(HideableInput), color) });

      hidden = true;
      m.redraw.sync();
      hidden = false;
      m.redraw.sync();
      await press('Enter');

      expect(color()).toBe('#000000');
    });
  });
});
