import { jest } from '@jest/globals';

let cursorTop = 0;
jest.unstable_mockModule('textarea-caret', () => ({ default: () => ({ top: cursorTop, left: 0, height: 20 }) }));

const { default: focusInPlace } = await import('../../../../src/common/utils/focusInPlace');

// jsdom has no layout: a 100px tall editor scrolled to the given place.
const editor = (scrollTop: number) => {
  const el = document.createElement('textarea');
  Object.defineProperty(el, 'clientHeight', { value: 100 });
  document.body.append(el);
  el.scrollTop = scrollTop;
  return el;
};

afterEach(() => {
  document.body.innerHTML = '';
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
