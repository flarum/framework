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

    expect(onchange).not.toHaveBeenCalledWith({ target: { value: '#000000' } });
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

  // A redraw left pending by one test would run in the next.
  afterEach(pendingRedraw);

  function render(color: Stream<string>, attrs = {}) {
    return mq({ view: () => bidi(m(ColorPreviewInput, attrs), color) });
  }

  // On Enter, the browser sends `change` and submits before Mithril redraws.
  function trigger(input: ReturnType<typeof mq>, event: string, data = {}) {
    input.trigger(field, event, { bubbles: true, redraw: false, ...data });
  }

  it.each([
    ['corrects an invalid value', '#fe', '#000000'],
    ['expands the 3-digit shorthand', '#abc', '#aabbcc'],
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

  it('corrects an invalid value that was not edited', () => {
    const color = Stream('#fe');

    trigger(render(color), 'keydown', { key: 'Enter' });

    expect(color()).toBe('#000000');
  });

  it.each([
    ['another key', { key: 'd' }],
    ['an Enter that commits an IME composition', { key: 'Enter', isComposing: true }],
  ])('leaves the value alone on %s', (_, data) => {
    const color = Stream('#fe');

    trigger(render(color), 'keydown', data);

    expect(color()).toBe('#fe');
  });

  it('still calls the onkeydown it was given', () => {
    const onkeydown = jest.fn();

    trigger(render(Stream('#fe'), { onkeydown }), 'keydown', { key: 'Enter' });

    expect(onkeydown).toHaveBeenCalledTimes(1);
  });

  it('does nothing on Enter in the swatch', () => {
    const onchange = jest.fn();
    const input = mq(ColorPreviewInput, { value: '#fe', onchange });

    input.trigger('input[type=color]', 'keydown', { key: 'Enter', bubbles: true });

    expect(onchange).not.toHaveBeenCalled();
  });

  it.each([
    ['Enter', 'keydown', { key: 'Enter' }],
    ['leaving the field', 'blur', {}],
  ])('expands the 3-digit shorthand in its own case on %s', (_, event, data) => {
    const color = Stream('#aBC');

    trigger(render(color), event, data);

    expect(color()).toBe('#aaBBCC');
  });
});

describe('ColorPreviewInput shares keydown with its surroundings', () => {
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

  it.each(['stopPropagation', 'stopImmediatePropagation'] as const)('corrects on Enter when the given onkeydown calls %s', async (stop) => {
    const color = Stream('#fe');
    const onkeydown = jest.fn((event: KeyboardEvent) => event[stop]());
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
    ['corrects on Enter in the text field', 'input.FormControl', '#000000'],
    ['does nothing on Enter in another input', 'input[type=checkbox]', '#fe'],
  ])('%s when an extension wraps the view', async (_, selector, saved) => {
    class WrappedInput extends ColorPreviewInput {
      view(vnode: Mithril.Vnode<IColorPreviewInputAttrs, this>) {
        return m('div', m('input', { type: 'checkbox' }), super.view(vnode));
      }
    }
    const color = Stream('#fe');
    m.mount(root, { view: () => bidi(m(WrappedInput), color) });

    await press('Enter', selector);

    expect(color()).toBe(saved);
  });

  it('still renders the swatch when an extension removes the text field', () => {
    class SwatchOnlyInput extends ColorPreviewInput {
      view(vnode: Mithril.Vnode<IColorPreviewInputAttrs, this>) {
        const wrapper = super.view(vnode);
        (wrapper.children as Mithril.ChildArray).shift();
        return wrapper;
      }
    }

    m.mount(root, { view: () => m(SwatchOnlyInput, { value: '#123456' }) });

    expect(root.querySelectorAll('input')).toHaveLength(1);
    expect(root.querySelector<HTMLInputElement>('input[type=color]')!.value).toBe('#123456');
  });
});
