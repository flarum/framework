import { jest } from '@jest/globals';

let insertText: typeof import('../../../../src/common/utils/insertText').default;
let textarea: HTMLTextAreaElement;

/**
 * jsdom has no `execCommand`. Like WebKit's, inserting nothing also takes the
 * line break before the cursor when no text is left after it.
 */
const execCommand = jest.fn((command: string, _ui?: boolean, text: string = '') => {
  const { value, selectionStart: start, selectionEnd: end } = textarea;
  let from = start;

  if (command === 'delete') {
    if (start === end) from--;
  } else if (command === 'insertText') {
    if (!text && end === value.length && value[start - 1] === '\n') from--;
  } else {
    throw new Error(`Unexpected command: ${command}`);
  }

  textarea.setRangeText(text, Math.max(from, 0), end, 'end');
  return true;
});

const oninput = jest.fn();

beforeEach(async () => {
  // The module remembers whether the browser can edit the field.
  jest.resetModules();
  ({ default: insertText } = await import('../../../../src/common/utils/insertText'));

  document.execCommand = execCommand as typeof document.execCommand;
  execCommand.mockClear();
  oninput.mockClear();
  textarea = document.body.appendChild(document.createElement('textarea'));
  textarea.addEventListener('input', oninput);
});

afterEach(() => textarea.remove());

function replace(value: string, start: number, end: number, text: string): string {
  textarea.value = value;
  textarea.setSelectionRange(start, end);

  const cursor = start + text.length;
  insertText(textarea, { text, selectionStart: cursor, selectionEnd: cursor });
  expect([textarea.selectionStart, textarea.selectionEnd]).toEqual([cursor, cursor]);

  return textarea.value;
}

test('removing the last line keeps the line break before it', () => {
  expect(replace('a\n\n- ', 3, 5, '')).toBe('a\n\n');
  // The browser did it, so it can be undone.
  expect(oninput).not.toHaveBeenCalled();
});

test('removing text in the middle removes only that', () => {
  expect(replace('a\nb\nc', 2, 3, '')).toBe('a\n\nc');
});

test('inserts and replaces text', () => {
  expect(replace('a\n', 2, 2, 'b')).toBe('a\nb');
  expect(replace('a b c', 2, 3, 'd')).toBe('a d c');
});

test('sets the value itself when the browser cannot edit the field', () => {
  execCommand.mockReturnValueOnce(false);

  expect(replace('a\n- ', 2, 4, '')).toBe('a\n');
  expect(oninput).toHaveBeenCalledTimes(1);
});

test.each([
  ['can', true],
  ['cannot', false],
])('inserting nothing with nothing selected changes nothing when the browser %s edit the field', (_name, canEdit) => {
  execCommand.mockReturnValueOnce(canEdit);
  replace('', 0, 0, 'b');
  oninput.mockClear();

  expect(replace('a\n', 2, 2, '')).toBe('a\n');
  expect(oninput).not.toHaveBeenCalled();
});
