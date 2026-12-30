import { jest } from '@jest/globals';
import { app } from '../../../../src/forum';
import pageScrollLock from '../../../../src/common/utils/PageScrollLock';
import anchorScroll from '../../../../src/common/utils/anchorScroll';
import PageState from '../../../../src/common/states/PageState';

const page = document.documentElement;
const holders = [{}, {}];

let iOS: boolean;

beforeEach(() => {
  iOS = true;
  (window as any).CSS = { supports: (property: string) => iOS && property === '-webkit-touch-callout' };
  document.body.innerHTML = '<div id="dialog"><p>Text</p><input value="Text" /><input type="range" /></div>';
});

afterEach(() => {
  holders.forEach((holder) => pageScrollLock.unlock(holder));
  delete (window as any).CSS;
  delete (window as any).visualViewport;
});

const lock = () => pageScrollLock.lock(holders[0]);
const unlock = () => pageScrollLock.unlock(holders[0]);

function dragIsPrevented(target: Element, { x = 0, y = -20, fingers = 1 } = {}): boolean {
  const touch = (type: string, clientX: number, clientY: number) => {
    const event = new Event(type, { bubbles: true, cancelable: true, composed: true });
    target.dispatchEvent(Object.assign(event, { touches: Array(fingers).fill({ clientX, clientY }) }));

    return event.defaultPrevented;
  };

  touch('touchstart', 100, 100);

  return touch('touchmove', 100 + x, 100 + y);
}

/** jsdom lays nothing out, so the size of the content is set here. */
function overflowing(element: HTMLElement, overflow: string, size: { scrollHeight?: number; scrollWidth?: number; scrollTop?: number }) {
  element.style.overflowX = element.style.overflowY = overflow;
  Object.entries(size).forEach(([key, value]) => Object.defineProperty(element, key, { configurable: true, value }));
}

const dialog = () => document.querySelector<HTMLElement>('#dialog')!;
const paragraph = () => document.querySelector('p')!;
const fields = () => document.querySelectorAll('input');

test('keeps the page locked until everything that locked it is done', () => {
  const [first, second] = holders;
  pageScrollLock.lock(first);
  pageScrollLock.lock(first);
  pageScrollLock.lock(second);

  pageScrollLock.unlock(first);
  expect(page.classList).toContain('scrollLocked');
  expect(dragIsPrevented(paragraph())).toBe(true);

  pageScrollLock.unlock(second);
  expect(page.classList).not.toContain('scrollLocked');
  expect(dragIsPrevented(paragraph())).toBe(false);
});

describe('a finger moved on what covers the page', () => {
  test('does not scroll the page when there is nothing else to scroll', () => {
    overflowing(dialog(), 'auto', {});
    lock();

    expect(dragIsPrevented(paragraph())).toBe(true);
  });

  test('is left alone by browsers that keep to the hidden overflow', () => {
    iOS = false;
    lock();

    expect(page.classList).toContain('scrollLocked');
    expect(dragIsPrevented(paragraph())).toBe(false);
  });

  test.each([
    ['up from the top', 0, -20, false],
    ['down from the top', 0, 20, true],
    ['down from the end', 500, 20, false],
    ['up from the end', 500, -20, true],
  ])('scrolls its content only as far as that goes: %s', (_, scrollTop, y, prevented) => {
    overflowing(dialog(), 'auto', { scrollHeight: 500, scrollTop });
    lock();

    expect(dragIsPrevented(paragraph(), { y })).toBe(prevented);
  });

  test('scrolls what is wider than its box sideways, and nothing else', () => {
    overflowing(dialog(), 'auto', { scrollWidth: 500 });
    lock();

    expect(dragIsPrevented(paragraph(), { x: 20, y: 0 })).toBe(false);
    expect(dragIsPrevented(paragraph())).toBe(true);
  });

  // The first move of a swipe is a few pixels, often more sideways than not.
  test.each([
    ['up', 0, -8, false],
    ['level', 0, 0, false],
    ['level at the end', 500, 0, false],
    ['up at the end', 500, -8, true],
  ])('scrolls its content up and down when it starts out sideways: %s', (_, scrollTop, y, prevented) => {
    overflowing(dialog(), 'auto', { scrollHeight: 500, scrollTop });
    lock();

    expect(dragIsPrevented(paragraph(), { x: 13, y })).toBe(prevented);
  });

  test('scrolls content inside a web component', () => {
    const scroller = document.createElement('div');
    dialog().attachShadow({ mode: 'open' }).append(scroller);
    overflowing(scroller, 'auto', { scrollHeight: 500 });
    lock();

    expect(dragIsPrevented(scroller)).toBe(false);
  });

  test('does not take clipped content, or the page, for something that scrolls', () => {
    overflowing(dialog(), 'hidden', { scrollHeight: 500 });
    overflowing(document.body, 'auto', { scrollHeight: 5000 });
    lock();

    expect(dragIsPrevented(paragraph())).toBe(true);
    document.body.removeAttribute('style');
    delete (document.body as any).scrollHeight;
  });

  test('can pinch, and move around a zoomed page', () => {
    lock();
    expect(dragIsPrevented(paragraph(), { fingers: 2 })).toBe(false);

    (window as any).visualViewport = Object.assign(new EventTarget(), { scale: 2 });
    expect(dragIsPrevented(paragraph())).toBe(false);
  });

  test.each(['input[type="range"]', 'video', 'audio'])('can move the slider of %s', (selector) => {
    dialog().append(document.createElement('video'), document.createElement('audio'));
    lock();

    expect(dragIsPrevented(document.querySelector(selector)!, { x: 20, y: 0 })).toBe(false);
  });
});

// iOS scrolls the page to bring a field into view above the keyboard, even one
// in something fixed over the page.
describe('when the page is scrolled for the keyboard', () => {
  let scrollTo: jest.SpiedFunction<typeof window.scrollTo>;

  function moveTo(top: number) {
    ['scrollY', 'pageYOffset'].forEach((key) => Object.defineProperty(window, key, { configurable: true, value: top }));
  }

  // Browsers send the event some time after the scroll.
  function scrollPage(top: number) {
    moveTo(top);
    window.dispatchEvent(new Event('scroll'));
  }

  const viewport = () => window.visualViewport as unknown as EventTarget & { height: number };
  const use = (field: Element, type = 'click') => field.dispatchEvent(new Event(type, { bubbles: true, composed: true }));

  function openKeyboard(field: HTMLElement, scrolledTo: number) {
    field.focus();
    viewport().height = window.innerHeight / 2;
    scrollPage(scrolledTo);
  }

  beforeEach(() => {
    jest.useFakeTimers();
    window.app = app;
    app.current = new PageState(null);
    (window as any).visualViewport = Object.assign(new EventTarget(), { scale: 1, height: window.innerHeight });
    scrollPage(5000);
    scrollTo = jest.spyOn(window, 'scrollTo').mockImplementation((_: any, top?: number) => moveTo(top!));
    lock();
  });

  afterEach(() => {
    unlock();
    jest.useRealTimers();
    scrollTo.mockRestore();
    delete (window as any).scrollY;
    delete (window as any).pageYOffset;
  });

  test('it stays there until the field is left', () => {
    openKeyboard(fields()[0], 4904);
    expect(window.scrollY).toBe(4904);

    // Not at once: iOS would click something else than the button tapped.
    fields()[0].blur();
    expect(window.scrollY).toBe(4904);

    jest.runAllTimers();
    expect(window.scrollY).toBe(5000);
  });

  test('it stays there when the focus goes from one field to another', () => {
    openKeyboard(fields()[0], 4904);

    fields()[0].blur();
    fields()[1].focus();
    jest.runAllTimers();

    expect(window.scrollY).toBe(4904);
  });

  test('it goes back to where the reader was after several fields', () => {
    openKeyboard(fields()[0], 4904);
    openKeyboard(fields()[1], 5300);

    unlock();
    expect(window.scrollY).toBe(5000);
  });

  test('it goes back however long after the focus it was scrolled', () => {
    fields()[0].focus();
    jest.advanceTimersByTime(60_000);
    openKeyboard(fields()[0], 5233);

    unlock();
    expect(window.scrollY).toBe(5000);
  });

  test('it goes back after a field in a web component', () => {
    const field = document.createElement('input');
    dialog().attachShadow({ mode: 'open' }).append(field);
    openKeyboard(field, 4904);

    unlock();
    expect(window.scrollY).toBe(5000);
  });

  test('it goes back to the same content when more was added above it', () => {
    openKeyboard(fields()[0], 4904);

    const offset = jest
      .spyOn(($ as any).fn, 'offset')
      .mockReturnValueOnce({ top: 100, left: 0 })
      .mockReturnValueOnce({ top: 1300, left: 0 });
    anchorScroll(dialog(), () => {});
    offset.mockRestore();
    expect(window.scrollY).toBe(6104);
    window.dispatchEvent(new Event('scroll'));

    unlock();
    expect(window.scrollY).toBe(6200);
  });

  test('it says so until the page is back', () => {
    expect(pageScrollLock.movedForKeyboard()).toBe(false);

    openKeyboard(fields()[0], 4904);
    expect(pageScrollLock.movedForKeyboard()).toBe(true);

    unlock();
    expect(pageScrollLock.movedForKeyboard()).toBe(false);
  });

  test('it stays there while something else still covers the page', () => {
    openKeyboard(fields()[0], 4904);
    pageScrollLock.lock(holders[1]);

    unlock();
    expect(window.scrollY).toBe(4904);

    pageScrollLock.unlock(holders[1]);
    expect(window.scrollY).toBe(5000);
  });

  test('it is left where it was scrolled to since', () => {
    openKeyboard(fields()[0], 4904);
    dialog().remove();
    scrollPage(300);
    unlock();

    expect(scrollTo).not.toHaveBeenCalled();
  });

  // A page starts at its top, which can be where the keyboard left the last
  // one, and does so while the field that led to it may still have the focus.
  test.each([4904, 0])('another page opened meanwhile is left at its top, from %i', (scrolledTo) => {
    openKeyboard(fields()[0], scrolledTo);

    app.current = new PageState(null);
    scrollPage(0);
    unlock();

    expect(window.scrollY).toBe(0);
  });

  // iOS can scroll before the viewport says that the keyboard is open. With a
  // hardware keyboard, the viewport never changes.
  test.each(['click', 'keydown'])('it goes back when the viewport stays the same after a %s', (type) => {
    fields()[0].focus();
    use(fields()[0], type);
    scrollPage(4719);
    expect(pageScrollLock.movedForKeyboard()).toBe(true);

    unlock();
    expect(window.scrollY).toBe(5000);
  });

  test('it goes back when the keyboard of a field focused by the window is reported late', () => {
    fields()[0].focus();
    scrollPage(4719);
    viewport().height /= 2;
    viewport().dispatchEvent(new Event('resize'));

    unlock();
    expect(window.scrollY).toBe(5000);
  });

  test.each(['<textarea></textarea>', '<div contenteditable="true" tabindex="0"></div>'])('it goes back after a tap on %s', (html) => {
    dialog().innerHTML = html;
    const field = dialog().firstElementChild as HTMLElement;
    field.focus();
    use(field);
    scrollPage(4904);

    unlock();
    expect(window.scrollY).toBe(5000);
  });

  test('it goes back after a tap on a field in a web component', () => {
    const field = document.createElement('input');
    dialog().attachShadow({ mode: 'open' }).append(field);
    field.focus();
    use(field);
    scrollPage(4904);

    unlock();
    expect(window.scrollY).toBe(5000);
  });

  // A window can focus its field by itself, which needn't open the keyboard.
  test('scrolling is left alone while a field is focused but not used', () => {
    fields()[0].focus();
    scrollPage(5100);
    unlock();

    expect(scrollTo).not.toHaveBeenCalled();
  });

  test('scrolling is left alone once the field that was used is left', () => {
    dialog().insertAdjacentHTML('beforeend', '<button></button>');
    fields()[0].focus();
    use(fields()[0]);
    fields()[0].blur();
    jest.runAllTimers();

    dialog().querySelector('button')!.focus();
    scrollPage(5100);
    unlock();

    expect(scrollTo).not.toHaveBeenCalled();
  });

  test('scrolling is left alone once the focus went from the field straight to something else', () => {
    dialog().insertAdjacentHTML('beforeend', '<button></button>');
    fields()[0].focus();
    use(fields()[0]);
    dialog().querySelector('button')!.focus();
    scrollPage(5100);
    unlock();

    expect(scrollTo).not.toHaveBeenCalled();
  });

  test('scrolling is left alone after a tap on something else than the focused field', () => {
    fields()[0].focus();
    use(paragraph());
    scrollPage(5100);
    unlock();

    expect(scrollTo).not.toHaveBeenCalled();
  });

  test('it goes back when more is typed before the browser sends the event', () => {
    fields()[0].focus();
    use(fields()[0], 'keydown');
    moveTo(4719);
    use(fields()[0], 'keydown');
    window.dispatchEvent(new Event('scroll'));

    unlock();
    expect(window.scrollY).toBe(5000);
  });

  test('it is left where it was scrolled to after the keyboard had put it back', () => {
    openKeyboard(fields()[0], 0);
    scrollPage(5000);
    fields()[0].blur();
    scrollPage(0);
    unlock();

    expect(scrollTo).not.toHaveBeenCalled();
  });

  test.each(['<button></button>', '<input type="radio" />', '<input readonly />'])('scrolling is left alone after a tap on %s', (html) => {
    dialog().innerHTML = html;
    const control = dialog().firstElementChild as HTMLElement;
    control.focus();
    use(control);
    scrollPage(5100);
    unlock();

    expect(scrollTo).not.toHaveBeenCalled();
  });

  test('it goes back to where the page was when the field was first used', () => {
    fields()[0].focus();
    scrollPage(5300);
    use(fields()[0]);
    scrollPage(5100);

    unlock();
    expect(window.scrollY).toBe(5300);
  });

  test('it is not taken for moved when content was added above it', () => {
    openKeyboard(fields()[0], 5000);
    moveTo(6200);
    pageScrollLock.shift(1200);
    window.dispatchEvent(new Event('scroll'));

    expect(pageScrollLock.movedForKeyboard()).toBe(false);
  });

  test('it goes back to where the reader was taken meanwhile', () => {
    openKeyboard(fields()[0], 4904);

    moveTo(8000);
    pageScrollLock.rememberPlace();
    window.dispatchEvent(new Event('scroll'));
    expect(pageScrollLock.movedForKeyboard()).toBe(false);

    scrollPage(7800);
    unlock();
    expect(window.scrollY).toBe(8000);
  });
});
