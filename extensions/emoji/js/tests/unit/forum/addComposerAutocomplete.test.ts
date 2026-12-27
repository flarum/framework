import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import TextEditor from 'flarum/common/components/TextEditor';
import type EditorDriverInterface from 'flarum/common/utils/EditorDriverInterface';
import { jest } from '@jest/globals';
import m from 'mithril';
import addComposerAutocomplete from '../../../src/forum/addComposerAutocomplete';
import emojiMap from '../../../src/forum/emojiMap';

let root: HTMLElement;
let textarea: HTMLTextAreaElement;
let composerState: { editor: EditorDriverInterface | null; coversScreen?: () => boolean };

// BasicEditorDriver runs the input listeners on both `input` and `keyup` for each keystroke.
function type(value: string) {
  textarea.value = value;
  textarea.setSelectionRange(value.length, value.length);
  textarea.dispatchEvent(new Event('input'));
  textarea.dispatchEvent(new KeyboardEvent('keyup'));
}

const ESCAPE = { key: 'Escape', keyCode: 27, which: 27, bubbles: true, cancelable: true } as KeyboardEventInit;

// The composer handles Escape on an ancestor of the editor.
function pressEscape(): boolean {
  let reachedComposer = false;
  const listener = () => (reachedComposer = true);
  root.addEventListener('keydown', listener);
  textarea.dispatchEvent(new KeyboardEvent('keydown', ESCAPE));
  textarea.dispatchEvent(new KeyboardEvent('keyup', ESCAPE));
  root.removeEventListener('keydown', listener);

  return reachedComposer;
}

function moveCaretTo(position: number) {
  textarea.setSelectionRange(position, position);
  textarea.dispatchEvent(new MouseEvent('click'));
}

function dropdownVisible(): boolean {
  const dropdown = root.querySelector<HTMLElement>('.EmojiDropdown');

  return !!dropdown && dropdown.style.display !== 'none';
}

// jsdom has no visual viewport.
const viewport = new EventTarget();

beforeAll(() => {
  Object.defineProperty(window, 'visualViewport', { value: viewport });
  // simple-emoji-map also exports `variants`, which the webpack bundle leaves out but Jest's CommonJS interop keeps.
  delete (emojiMap as any).variants;
  bootstrapForum();
  app.store.pushPayload({
    data: { type: 'forums', id: '1', attributes: { 'flarum-emoji.cdn': 'https://example.com/twemoji/[version]/' } },
  } as any);
  app.forum = app.store.getById('forums', '1')!;
  addComposerAutocomplete();
  // The extension extends TextEditor by path, which applies once its chunk registers it.
  flarum.reg.add('core', 'common/components/TextEditor', TextEditor);
});

beforeEach(async () => {
  root = document.createElement('div');
  document.body.append(root);

  composerState = { editor: null };

  const built = new Promise<void>((resolve) => {
    m.mount(root, {
      view: () => m(TextEditor, { composer: composerState, value: '', onchange: () => {}, onsubmit: () => {}, onTextEditorBuilt: resolve }),
    });
  });

  await built;
  textarea = root.querySelector('textarea')!;
});

afterEach(() => {
  m.mount(root, null);
  root.remove();
});

test('shows suggestions while an emoji is being typed', () => {
  type('Hi :smi');

  expect(dropdownVisible()).toBe(true);
});

test('Escape closes the dropdown, and keyup does not reopen it', () => {
  type('Hi :smi');

  expect(pressEscape()).toBe(false);
  expect(dropdownVisible()).toBe(false);
});

test('a second Escape is left for the composer', () => {
  type('Hi :smi');
  pressEscape();

  expect(pressEscape()).toBe(true);
});

test('keeps the dropdown closed when the caret moves within the dismissed emoji', () => {
  type('Hi :smi');
  pressEscape();
  moveCaretTo('Hi :sm'.length);

  expect(dropdownVisible()).toBe(false);
});

test('keeps the dropdown closed when the caret leaves the dismissed emoji and comes back', () => {
  type('Hi :smi');
  pressEscape();
  moveCaretTo(1);
  moveCaretTo('Hi :smi'.length);

  expect(dropdownVisible()).toBe(false);
});

test('opens the dropdown for another emoji after one is dismissed', () => {
  type('Hi :smi :smi');
  pressEscape();
  moveCaretTo('Hi :smi'.length);

  expect(dropdownVisible()).toBe(true);
});

test('keeps every dismissed emoji closed until the text changes', () => {
  type('Hi :smi :smi');
  pressEscape();
  moveCaretTo('Hi :smi'.length);
  pressEscape();
  moveCaretTo('Hi :smi :smi'.length);
  expect(dropdownVisible()).toBe(false);

  moveCaretTo('Hi :smi'.length);
  expect(dropdownVisible()).toBe(false);
});

test('leaves Escape for the composer when no emoji matches', () => {
  type('Hi :smiqqqqq');

  expect(dropdownVisible()).toBe(false);
  expect(pressEscape()).toBe(true);
});

test('Escape with no matching emoji does not dismiss the emoji', () => {
  type('Hi :smiqqqqq');
  pressEscape();
  moveCaretTo('Hi :smi'.length);

  expect(dropdownVisible()).toBe(true);
});

// Undo can restore a selection along with the text.
function typeSelected(value: string, start: number, end: number) {
  textarea.value = value;
  textarea.setSelectionRange(start, end);
  textarea.dispatchEvent(new Event('input'));
}

test('reopens the dismissed emoji after text changes that leave a selection', () => {
  type('Hi :smi');
  pressEscape();
  typeSelected('Bye :smi', 0, 3);
  typeSelected('Hi :smi', 0, 2);
  moveCaretTo('Hi :smi'.length);

  expect(dropdownVisible()).toBe(true);
});

test('closes the dropdown when an edit leaves a selection, and leaves Escape for the composer', () => {
  type('Hi :smil');
  typeSelected('Hi :smiqqqqq', 'Hi :smi'.length, 'Hi :smiqqqqq'.length);

  expect(dropdownVisible()).toBe(false);
  expect(pressEscape()).toBe(true);

  moveCaretTo('Hi :smi'.length);
  expect(dropdownVisible()).toBe(true);
});

test('reopens the dropdown once the dismissed emoji changes', () => {
  type('Hi :smi');
  pressEscape();
  type('Hi :smil');

  expect(dropdownVisible()).toBe(true);
});

describe('a composer that covers the screen', () => {
  // jsdom has no layout: the header ends 4px above an editor of 300px, and the list is 200px tall.
  let tops: Record<string, number>;
  let composer: HTMLElement;
  let style: HTMLElement;

  beforeEach(() => {
    tops = { 'Composer-content': 186, editor: 190 };
    style = document.createElement('style');
    style.textContent = '.EmojiDropdown { height: 200px; }';
    document.head.append(style);

    composer = document.createElement('div');
    composer.className = 'Composer';
    composer.innerHTML = '<div class="Composer-content"></div>';
    root.replaceWith(composer);
    composer.firstElementChild!.append(root);
    root.className = 'editor';
    root.style.position = 'relative';
    root.style.height = '300px';
    composerState.coversScreen = () => true;

    jest.spyOn(HTMLElement.prototype, 'offsetParent', 'get').mockReturnValue(root);
    jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{}] as unknown as DOMRectList);
    jest.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
      return { top: tops[this.classList[0]] ?? 0, left: 0 } as DOMRect;
    });
  });

  afterEach(() => {
    jest.restoreAllMocks();
    style.remove();
    composer.replaceWith(root);
  });

  test.each([
    ['below the caret, scrolling, when there is more room there', 120, 135, '165px'],
    ['above the caret, scrolling, when there is more room there', 180, -4, '169px'],
  ])('puts the suggestions %s', (_, caret, top, maxHeight) => {
    jest.spyOn(composerState.editor!, 'getCaretCoordinates').mockReturnValue({ top: caret, left: 0 });

    type('Hi :smi');

    const dropdown = root.querySelector<HTMLElement>('.EmojiDropdown')!;
    expect(dropdown.style.top).toBe(`${top}px`);
    expect(dropdown.style.maxHeight).toBe(maxHeight);
  });

  test('starts the suggestions at the top of the content, over its header, when there is too little room beside the caret', () => {
    tops['ComposerBody-header'] = 186;
    composer.firstElementChild!.insertAdjacentHTML('afterbegin', '<ul class="ComposerBody-header" style="height: 44px"></ul>');
    root.style.height = '60px';
    jest.spyOn(composerState.editor!, 'getCaretCoordinates').mockReturnValue({ top: 20, left: 0 });

    type('Hi :smi');

    const dropdown = root.querySelector<HTMLElement>('.EmojiDropdown')!;
    expect(dropdown.style.top).toBe('-4px');
    expect(dropdown.style.maxHeight).toBe('120px');
  });

  test('puts the suggestions below the line the text has wrapped onto', () => {
    jest.spyOn(composerState.editor!, 'getCaretCoordinates').mockImplementation((position) => ({ top: position === 7 ? 41 : 20, left: 0 }));

    type('Hi :smi');

    expect(root.querySelector<HTMLElement>('.EmojiDropdown')!.style.top).toBe('56px');
  });

  test('places the open suggestions again when a soft keyboard resizes the editor', async () => {
    jest.spyOn(composerState.editor!, 'getCaretCoordinates').mockReturnValue({ top: 20, left: 0 });
    type('Hi :smi');

    const dropdown = root.querySelector<HTMLElement>('.EmojiDropdown')!;
    expect(dropdown.style.maxHeight).toBe('');

    root.style.height = '180px';
    viewport.dispatchEvent(new Event('resize'));
    await new Promise(requestAnimationFrame);

    expect(dropdown.style.maxHeight).toBe('145px');
  });
});

test('keeps the scroll position when an arrow key is released', () => {
  type('Hi :smi');
  const dropdown = root.querySelector<HTMLElement>('.EmojiDropdown')!;
  textarea.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown', keyCode: 40, which: 40 } as KeyboardEventInit));
  dropdown.scrollTop = 60;
  textarea.dispatchEvent(new KeyboardEvent('keyup', { key: 'ArrowDown' }));

  expect(dropdown.scrollTop).toBe(60);
});

test('unmounts the suggestions with the editor, for their tooltips to go too', () => {
  type('Hi :smi');
  const container = root.querySelector('.ComposerBody-emojiDropdownContainer')!;
  m.mount(root, null);

  expect(container.childElementCount).toBe(0);
});
