import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import { jest } from '@jest/globals';
import app from '../../../../src/forum/app';
import PageState from '../../../../src/common/states/PageState';
import PhoneTitleRow from '../../../../src/forum/utils/PhoneTitleRow';
import phoneHeaderHeight from '../../../../src/forum/utils/phoneHeaderHeight';

const size = (element: Element, height: number) => Object.defineProperty(element, 'offsetHeight', { value: height, configurable: true });

let appElement: HTMLElement;
let titleRow: PhoneTitleRow;
let stream: { scrollAdjustment: number; paused: boolean; settling: boolean };

const isHidden = () => appElement.classList.contains('titleRowHidden');

const scrollTo = (...tops: number[]) =>
  tops.forEach((top) => {
    appElement.getBoundingClientRect = () => ({ top: -top }) as DOMRect;
    titleRow.update(top);
  });

beforeAll(() => bootstrapForum());

beforeEach(() => {
  document.body.innerHTML =
    '<div id="app" class="App App--phoneHeaderLogo"><div id="app-navigation" style="height: 46px"></div><div id="content"><div class="App-titleControl"></div></div></div>';
  appElement = document.getElementById('app')!;
  size(document.querySelector('.App-titleControl')!, 40);
  Object.defineProperty(document.documentElement, 'scrollHeight', { value: 10000, configurable: true });

  stream = { scrollAdjustment: 0, paused: false, settling: false };
  app.current = new PageState(null);
  app.current.set('stream', stream);

  titleRow = new PhoneTitleRow();
  scrollTo(0);
});

describe('PhoneTitleRow', () => {
  test('hides scrolling down and comes back scrolling well up', () => {
    scrollTo(1000, 1100);
    expect(isHidden()).toBe(true);

    scrollTo(1050, 1005);
    expect(isHidden()).toBe(false);

    scrollTo(1010, 1020);
    expect(isHidden()).toBe(true);
  });

  test('stays hidden for a line or two scrolled back to reread', () => {
    scrollTo(1000, 1100, 1080, 1060, 1030);
    expect(isHidden()).toBe(true);

    scrollTo(1060, 1100, 1070, 1040);
    expect(isHidden()).toBe(true);
  });

  test("a finger's wobble doesn't start the scroll up over", () => {
    scrollTo(1000, 1100, 1070, 1045, 1046, 1030, 1010);
    expect(isHidden()).toBe(false);
  });

  test('stays for a small movement down', () => {
    scrollTo(1000, 1100, 1050, 1000, 1003, 1008);
    expect(isHidden()).toBe(false);
  });

  test('always shows at the top of the page', () => {
    scrollTo(100, 200, 40);
    expect(isHidden()).toBe(false);
  });

  test('ignores what the post stream scrolled to keep the reader in place', () => {
    scrollTo(1000, 1100);
    stream.scrollAdjustment -= 500;
    scrollTo(650, 700);
    stream.scrollAdjustment -= 300;
    scrollTo(450);

    expect(isHidden()).toBe(true);
  });

  test('ignores a jump that lasts a single frame', () => {
    scrollTo(1000, 1100, 500);
    expect(isHidden()).toBe(true);

    scrollTo(600);
    expect(isHidden()).toBe(true);
  });

  // The browser moves the page to keep the reader's place when the list above them changes.
  test('ignores single movements far apart', () => {
    let now = performance.now();
    const clock = jest.spyOn(performance, 'now').mockImplementation(() => now);

    scrollTo(1000, 900, 800);
    [820, 880, 940].forEach((top) => {
      now += 1000;
      scrollTo(top);
    });
    expect(isHidden()).toBe(false);

    now += 16;
    scrollTo(960);
    expect(isHidden()).toBe(true);

    clock.mockRestore();
  });

  test.each(['paused', 'settling'] as const)('stays as it is while a jump to a post is %s', (state) => {
    scrollTo(1000, 1100);
    stream[state] = true;
    scrollTo(800, 700, 600);
    expect(isHidden()).toBe(true);

    stream[state] = false;
    scrollTo(560, 510);
    expect(isHidden()).toBe(false);
  });

  test('shows on a new page', () => {
    scrollTo(1000, 1100);
    app.current = new PageState(null);
    scrollTo(3000);

    expect(isHidden()).toBe(false);
  });

  test('follows the page until stopped, and shows from then on', () => {
    const frames: FrameRequestCallback[] = [];
    const requestFrame = jest.spyOn(window, 'requestAnimationFrame').mockImplementation((callback) => frames.push(callback));
    const scrollWindowTo = (...tops: number[]) =>
      tops.forEach((top) => {
        appElement.getBoundingClientRect = () => ({ top: -top }) as DOMRect;
        Object.defineProperty(window, 'pageYOffset', { value: top, configurable: true });
        window.dispatchEvent(new Event('scroll'));
        frames.splice(0).forEach((callback) => callback(0));
      });

    titleRow.start();
    scrollWindowTo(1000, 1100);
    expect(isHidden()).toBe(true);

    titleRow.stop();
    expect(isHidden()).toBe(false);

    scrollWindowTo(1200, 1300, 1400);
    expect(isHidden()).toBe(false);

    requestFrame.mockRestore();
    Object.defineProperty(window, 'pageYOffset', { value: 0, configurable: true });
  });

  describe('while a modal or the composer locks the page', () => {
    const lock = (locked: boolean) => (document.documentElement.style.overflowY = locked ? 'hidden' : '');

    afterEach(() => lock(false));

    // iOS moves the page to show a field above the keyboard, and it isn't always put back.
    test.each([
      ['put back', 1100],
      ['left there', 881],
    ])('ignores the page being moved for the keyboard, then %s', (_, after) => {
      scrollTo(1000, 1100);

      lock(true);
      scrollTo(1000, 881);
      expect(isHidden()).toBe(true);

      lock(false);
      scrollTo(after, after - 20, after - 40);
      expect(isHidden()).toBe(true);

      scrollTo(after - 70, after - 110);
      expect(isHidden()).toBe(false);
    });

    // Unlocking doesn't scroll, so nothing would bring the row back afterwards.
    test('shows at the top of the page', () => {
      scrollTo(1000, 1100);
      lock(true);
      scrollTo(0);

      expect(isHidden()).toBe(false);
    });

    test('shows on a new page', () => {
      scrollTo(1000, 1100);
      lock(true);
      app.current = new PageState(null);
      scrollTo(3000);

      expect(isHidden()).toBe(false);
    });
  });

  test("ignores iOS's bounce at the end of the page", () => {
    const end = 10000 - window.innerHeight;
    scrollTo(end - 100, end, end + 80, end + 40, end + 5, end);

    expect(isHidden()).toBe(true);
  });
});

describe('phoneHeaderHeight', () => {
  beforeEach(() => appElement.style.setProperty('--title-row-offset', '40px'));

  test('includes the row only while it shows', () => {
    expect(phoneHeaderHeight()).toBe(86);

    titleRow.toggle(true);
    expect(phoneHeaderHeight()).toBe(46);
  });

  test('includes a hidden row that an open menu or keyboard focus keeps showing', () => {
    const row = document.querySelector<HTMLElement>('.App-titleControl')!;
    titleRow.toggle(true);

    row.classList.add('open');
    expect(phoneHeaderHeight()).toBe(86);

    row.classList.remove('open');
    expect(phoneHeaderHeight()).toBe(46);

    // jsdom counts only an autofocus element as :focus-visible.
    row.innerHTML = '<button autofocus></button>';
    row.querySelector('button')!.focus();
    expect(phoneHeaderHeight()).toBe(86);
  });

  test('is the bar alone while the title is in it', () => {
    appElement.style.removeProperty('--title-row-offset');
    expect(phoneHeaderHeight()).toBe(46);
  });

  // The post stream asks for it while scrolling, on every forum.
  test('measures nothing but the bar with the logo in the menu', () => {
    appElement.classList.remove('App--phoneHeaderLogo');
    const measured = jest.spyOn(window, 'getComputedStyle');

    expect(phoneHeaderHeight()).toBe(46);
    expect(measured).not.toHaveBeenCalledWith(appElement);

    measured.mockRestore();
  });

  test("still leaves room for a theme's own bar when it hides this one", () => {
    appElement.style.removeProperty('--title-row-offset');
    document.getElementById('app-navigation')!.style.display = 'none';
    expect(phoneHeaderHeight()).toBe(46);
  });
});
