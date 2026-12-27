import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import ColorPreviewInput, { type IColorPreviewInputAttrs } from '../../../../src/common/components/ColorPreviewInput';
import bidi from '../../../../src/common/utils/bidi';
import Stream from '../../../../src/common/utils/Stream';
import m from 'mithril';
import mq from 'mithril-query';
import { jest } from '@jest/globals';

import type Mithril from 'mithril';

beforeAll(() => bootstrapForum());

let root: HTMLElement;

beforeEach(() => {
  root = document.body.appendChild(document.createElement('div'));
});

afterEach(() => {
  m.mount(root, null);
  root.remove();
});

const pendingRedraw = () => new Promise((resolve) => setTimeout(resolve, 50));

function keydown(init: KeyboardEventInit, selector = 'input.FormControl') {
  root.querySelector(selector)!.dispatchEvent(new KeyboardEvent('keydown', { bubbles: true, ...init }));
}

async function press(key: string, selector?: string) {
  keydown({ key }, selector);
  await pendingRedraw();
}

async function leave(selector = 'input.FormControl') {
  root.querySelector(selector)!.dispatchEvent(new FocusEvent('blur'));
  await pendingRedraw();
}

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

  it('handles wrong values', async () => {
    const onchange = jest.fn();
    m.mount(root, { view: () => m(ColorPreviewInput, { value: '#fe', onchange }) });

    await leave('input[type=color]');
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
  it.each([
    ['corrects an invalid value', '#fe', '#000000'],
    ['expands the 3-digit shorthand in its own case', '#aBC', '#aaBBCC'],
    ['keeps an empty value', '', ''],
  ])('%s', (_, typed, saved) => {
    const color = Stream('#123456');
    m.mount(root, { view: () => bidi(m(ColorPreviewInput), color) });

    const input = root.querySelector<HTMLInputElement>('input.FormControl')!;
    input.value = typed;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    // On Enter, the browser sends `change` and submits before Mithril redraws.
    keydown({ key: 'Enter' });
    input.dispatchEvent(new Event('change', { bubbles: true }));

    expect(color()).toBe(saved);
  });

  it.each([
    ['another key', { key: 'd' }],
    ['an Enter that commits an IME composition', { key: 'Enter', isComposing: true }],
    ['an Enter that arrives once the IME composition has ended', { key: 'Enter', isComposing: false, keyCode: 229 }],
  ])('leaves the value alone on %s', (_, init) => {
    const color = Stream('#fe');
    m.mount(root, { view: () => bidi(m(ColorPreviewInput), color) });

    keydown(init);

    expect(color()).toBe('#fe');
  });

  it('does nothing on Enter in the swatch', () => {
    const onchange = jest.fn();
    m.mount(root, { view: () => m(ColorPreviewInput, { value: '#fe', onchange }) });

    keydown({ key: 'Enter' }, 'input[type=color]');

    expect(onchange).not.toHaveBeenCalled();
  });
});

describe.each([
  ['Enter', (selector?: string) => press('Enter', selector)],
  ['leaving the field', leave],
])('ColorPreviewInput corrects on %s', (_, finish) => {
  it('when the caller passes class instead of className', async () => {
    const color = Stream('#12');
    m.mount(root, { view: () => bidi(m(ColorPreviewInput, { class: 'Custom' }), color) });

    await finish('input:not([type=color])');

    expect(color()).toBe('#000000');
  });

  it.each<[string, (wrapper: Mithril.Vnode) => Mithril.Children]>([
    ['renders something before the wrapper', (wrapper) => [m('p'), wrapper]],
    ['sets its own oncreate on the wrapper', (wrapper) => Object.assign(wrapper, { attrs: { ...wrapper.attrs, oncreate: () => {} } })],
    ['renders the parts in its own element', (wrapper) => m('section', wrapper.children)],
  ])('when an extension %s', async (_, change) => {
    class ChangedInput extends ColorPreviewInput {
      view(vnode: Mithril.Vnode<IColorPreviewInputAttrs, this>) {
        return change(super.view(vnode)) as JSX.Element;
      }
    }
    const color = Stream('#12');
    m.mount(root, { view: () => bidi(m(ChangedInput), color) });

    await finish();

    expect(color()).toBe('#000000');
  });

  it('when an extension first renders the swatch only', async () => {
    let swatchOnly = true;
    class SwatchFirstInput extends ColorPreviewInput {
      view(vnode: Mithril.Vnode<IColorPreviewInputAttrs, this>) {
        const wrapper = super.view(vnode);
        if (swatchOnly) wrapper.children = (wrapper.children as Mithril.ChildArray).slice(-1);
        return wrapper;
      }
    }
    const color = Stream('#12');
    m.mount(root, { view: () => bidi(m(SwatchFirstInput), color) });

    swatchOnly = false;
    m.redraw.sync();
    await finish();

    expect(color()).toBe('#000000');
  });

  it('and leaves an input alone that an extension puts before the field', async () => {
    class LabelledInput extends ColorPreviewInput {
      view(vnode: Mithril.Vnode<IColorPreviewInputAttrs, this>) {
        const wrapper = super.view(vnode);
        (wrapper.children as Mithril.ChildArray).unshift(m('input', { name: 'label' }));
        return wrapper;
      }
    }
    const color = Stream('#12');
    m.mount(root, { view: () => bidi(m(LabelledInput), color) });

    const label = root.querySelector<HTMLInputElement>('input[name=label]')!;
    label.value = 'Label';
    await finish();

    expect(color()).toBe('#000000');
    expect(label.value).toBe('Label');
  });

  it.each([
    ['renders the field later', false],
    ['removes the field and renders it again', true],
  ])('when an extension %s', async (_, initiallyShown) => {
    let shown = initiallyShown;
    class OptionalInput extends ColorPreviewInput {
      view(vnode: Mithril.Vnode<IColorPreviewInputAttrs, this>) {
        return (shown ? super.view(vnode) : null) as JSX.Element;
      }
    }
    const color = Stream('#12');
    m.mount(root, { view: () => bidi(m(OptionalInput), color) });

    shown = false;
    m.redraw.sync();
    color('#abc');
    shown = true;
    m.redraw.sync();
    await finish();

    expect(color()).toBe('#aabbcc');
  });

  it.each([
    ['#11223344', '#11223344'],
    ['#12', '#000000'],
  ])('only what an extension does not accept: %s becomes %s', async (typed, saved) => {
    class AlphaInput extends ColorPreviewInput {
      protected correctedValue(value: string) {
        return /^#[a-f0-9]{8}$/i.test(value) ? value : super.correctedValue(value);
      }
    }
    const color = Stream(typed);
    m.mount(root, { view: () => bidi(m(AlphaInput), color) });

    await finish();

    expect(color()).toBe(saved);
  });
});

describe('ColorPreviewInput works with its surroundings', () => {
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

  it('corrects on another key that an extension chooses', async () => {
    class EscapableInput extends ColorPreviewInput {
      protected correctsOnKey(event: KeyboardEvent) {
        return event.key === 'Escape' || super.correctsOnKey(event);
      }
    }
    const color = Stream('#12');
    m.mount(root, { view: () => bidi(m(EscapableInput), color) });

    await press('Escape');

    expect(color()).toBe('#000000');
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

  it.each<[string, (field: Mithril.Vnode<Mithril.Attributes>) => Mithril.Vnode]>([
    ['rebuilds the field', (field) => m('input', { ...field.attrs, maxlength: 7 })],
    [
      'calls its onblur without the event',
      (field) => {
        const { onblur } = field.attrs;
        field.attrs.onblur = () => onblur();
        return field;
      },
    ],
  ])('corrects on leaving the field when an extension %s', async (_, change) => {
    class ChangedFieldInput extends ColorPreviewInput {
      view(vnode: Mithril.Vnode<IColorPreviewInputAttrs, this>) {
        const wrapper = super.view(vnode);
        const [field, ...others] = wrapper.children as Mithril.Vnode<Mithril.Attributes>[];
        wrapper.children = [change(field), ...others];
        return wrapper;
      }
    }
    const color = Stream('#12');
    m.mount(root, { view: () => bidi(m(ChangedFieldInput), color) });

    await leave();

    expect(color()).toBe('#000000');
  });

  it.each<[string, (original: () => Mithril.Vnode) => Mithril.Vnode]>([
    [
      'before the field',
      (original) => {
        const wrapper = original();
        (wrapper.children as Mithril.ChildArray).unshift(m('input', { name: 'label' }));
        return wrapper;
      },
    ],
    ['instead of the field', () => m('div', { className: 'ColorInput' }, m('input', { name: 'label' }))],
  ])('does nothing on Enter in an input that an extension later renders %s', async (_, change) => {
    let changed = false;
    class ChangingInput extends ColorPreviewInput {
      view(vnode: Mithril.Vnode<IColorPreviewInputAttrs, this>) {
        return changed ? change(() => super.view(vnode)) : super.view(vnode);
      }
    }
    const color = Stream('#12');
    m.mount(root, { view: () => bidi(m(ChangingInput), color) });

    changed = true;
    m.redraw.sync();
    const label = root.querySelector<HTMLInputElement>('input[name=label]')!;
    label.value = 'Label';
    await press('Enter', 'input[name=label]');

    expect(color()).toBe('#12');
    expect(label.value).toBe('Label');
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

    it('keeps the colour picked in the swatch', async () => {
      const color = Stream('#12');
      hidden = false;
      m.mount(root, { view: () => bidi(m(HideableInput), color) });

      hidden = true;
      m.redraw.sync();
      const swatch = root.querySelector<HTMLInputElement>('input[type=color]')!;
      swatch.value = '#abcdef';
      swatch.dispatchEvent(new Event('input', { bubbles: true }));
      await leave('input[type=color]');

      expect(color()).toBe('#abcdef');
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
