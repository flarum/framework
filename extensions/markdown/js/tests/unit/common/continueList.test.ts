import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import BasicEditorDriver from 'flarum/common/utils/BasicEditorDriver';
import { initialize } from '../../../src/common';

let editor: BasicEditorDriver;

beforeAll(() => {
  bootstrapForum();
  initialize();
});

afterEach(() => editor.destroy());

// `|` is the cursor, in the text and in the result.
function pressEnter(text: string, init: KeyboardEventInit = {}): string {
  editor = new BasicEditorDriver(document.body, {
    classNames: [],
    disabled: false,
    placeholder: '',
    value: text.replace('|', ''),
    oninput: () => {},
    inputListeners: [],
    onsubmit: () => {},
  });
  editor.moveCursorTo(text.indexOf('|'));

  const event = new KeyboardEvent('keydown', { key: 'Enter', cancelable: true, ...init });
  editor.el.dispatchEvent(event);

  // jsdom doesn't type: this is what the browser does with an Enter nobody handled.
  if (!event.defaultPrevented) editor.insertAtCursor('\n');

  const { value, selectionStart, selectionEnd } = editor.el;
  expect(selectionStart).toBe(selectionEnd);

  return `${value.slice(0, selectionStart)}|${value.slice(selectionEnd)}`;
}

describe('Enter on an empty item ends the list, leaving a blank line after it', () => {
  test.each([
    ['bulleted', '- a\n- |', '- a\n\n|'],
    ['numbered', '1. a\n2. |', '1. a\n\n|'],
    ['numbered with parentheses', '1) a\n2) |', '1) a\n\n|'],
    ['before a paragraph', '- a\n- |\n\nafter', '- a\n\n|\n\nafter'],
    ['before another item', '- a\n- |\n- b', '- a\n\n|\n- b'],
    ['before another numbered item', '1. a\n2. |\n3. b', '1. a\n\n|\n3. b'],
    ['after an item of several lines', '- a\n  more\n- |', '- a\n  more\n\n|'],
    ['after a line of non-breaking spaces', '- a\n\u00a0\n- |', '- a\n\u00a0\n\n|'],
    ['nested', '- a\n  - b\n  - |', '- a\n  - b\n\n|'],
    ['nested numbered', '1. a\n   1. b\n   2. |', '1. a\n   1. b\n\n|'],
  ])('%s', (_name, before, after) => {
    expect(pressEnter(before)).toBe(after);
  });
});

describe('Enter on an empty item adds no second blank line', () => {
  test.each([
    ['at the start of the text', '- |', '|'],
    ['after a blank line', 'text\n\n- |', 'text\n\n|'],
    ['after a blank line in a list', '- a\n\n- |', '- a\n\n|'],
    ['after a line of spaces and tabs', '- a\n \t\n- |', '- a\n \t\n|'],
  ])('%s', (_name, before, after) => {
    expect(pressEnter(before)).toBe(after);
  });
});

describe('Enter on an item with text continues the list', () => {
  test.each([
    ['bulleted', '- a|', '- a\n- |'],
    ['numbered', '9. a|', '9. a\n10. |'],
    ['nested', '- a\n  - b|', '- a\n  - b\n  - |'],
    ['in the middle of the item', '- a| b', '- a\n- | b'],
  ])('%s', (_name, before, after) => {
    expect(pressEnter(before)).toBe(after);
  });
});

test.each([
  ['outside a list', 'text|', {}, 'text\n|'],
  ['with Shift', '- a\n- |', { shiftKey: true }, '- a\n- \n|'],
  ['while composing text', '- a\n- |', { isComposing: true }, '- a\n- \n|'],
])('leaves Enter %s to the browser', (_name, before, init, after) => {
  expect(pressEnter(before, init)).toBe(after);
});
