import { jest } from '@jest/globals';

let cursorTop = 0;
const getCaretCoordinates = jest.fn((_field: HTMLTextAreaElement, _position: number) => ({ top: cursorTop, left: 0, height: 20 }));
jest.unstable_mockModule('textarea-caret', () => ({ default: getCaretCoordinates }));

const { default: focusInPlace } = await import('../../../../src/common/utils/focusInPlace');

// jsdom has no layout: a 100px tall editor scrolled to the given place.
const editor = (scrollTop: number, scrollHeight = 1000) => {
  const el = document.createElement('textarea');
  Object.defineProperty(el, 'clientHeight', { value: 100 });
  Object.defineProperty(el, 'scrollHeight', { value: scrollHeight });
  document.body.append(el);
  el.scrollTop = scrollTop;
  return el;
};

afterEach(() => {
  document.body.innerHTML = '';
  getCaretCoordinates.mockClear();
});

test('focuses without scrolling the page', () => {
  const el = document.body.appendChild(document.createElement('input'));
  const focus = jest.spyOn(el, 'focus');

  focusInPlace(el);

  expect(document.activeElement).toBe(el);
  expect(focus).toHaveBeenCalledWith({ preventScroll: true });
});

// The browser does this on focus, but not when told not to scroll.
test.each([
  ['above what shows', 500, 0, 0],
  ['below what shows', 0, 500, 420],
  ['in what shows', 480, 500, 480],
])('scrolls the text to a cursor %s', (_name, scrollTop, top, expected) => {
  cursorTop = top;
  const el = editor(scrollTop);

  focusInPlace(el);

  expect(el.scrollTop).toBe(expected);
});

test.each([
  ['forward', 7],
  ['backward', 2],
] as const)('scrolls to the moving end of a %s selection', (direction, position) => {
  const el = editor(0);
  el.value = 'some text';
  el.setSelectionRange(2, 7, direction);

  focusInPlace(el);

  expect(getCaretCoordinates).toHaveBeenCalledWith(el, position);
});

test('measures nothing when all the text shows', () => {
  focusInPlace(editor(0, 100));

  expect(getCaretCoordinates).not.toHaveBeenCalled();
});
