import { jest } from '@jest/globals';
import anchorScroll from '../../../../src/common/utils/anchorScroll';

afterEach(() => {
  document.body.innerHTML = '';
  jest.restoreAllMocks();
});

describe('anchorScroll', () => {
  // The post stream anchors to a post when a page of posts arrives, which can
  // be after the reader has left the discussion and the post is gone.
  it('redraws without anchoring when the element is not on the page', () => {
    const redraw = jest.fn();

    expect(() => anchorScroll('.PostStream-item[data-index="7"]', redraw)).not.toThrow();
    expect(redraw).toHaveBeenCalledTimes(1);
  });

  it('does not fail when the redraw removes the element', () => {
    document.body.innerHTML = '<div class="anchor"></div>';

    const redraw = jest.fn(() => {
      document.body.innerHTML = '';
    });

    expect(() => anchorScroll('.anchor', redraw)).not.toThrow();
    expect(redraw).toHaveBeenCalledTimes(1);
  });

  it('keeps the element where it was on screen across the redraw', () => {
    document.body.innerHTML = '<div class="anchor"></div>';

    // jsdom has no layout: the element sits at 500 before the redraw and 800
    // after it, with the window scrolled to 200.
    const tops = [500, 800];
    jest.spyOn(($ as any).fn, 'offset').mockImplementation(() => ({ top: tops.shift(), left: 0 }));

    const scrolledTo: number[] = [];
    jest.spyOn(($ as any).fn, 'scrollTop').mockImplementation(function (this: any, value?: number) {
      if (value === undefined) return 200;

      scrolledTo.push(value);

      return this;
    });

    const redraw = jest.fn();

    anchorScroll('.anchor', redraw);

    expect(redraw).toHaveBeenCalledTimes(1);
    // 300px below the top of the window before, so 300px below it after.
    expect(scrolledTo).toEqual([500]);
  });

  // On iOS a scroll write during momentum scrolling can throw the reader off.
  it('does not scroll when the element has not moved', () => {
    document.body.innerHTML = '<div class="anchor"></div>';

    jest.spyOn(($ as any).fn, 'offset').mockImplementation(() => ({ top: 500, left: 0 }));

    const scrolledTo: number[] = [];
    jest.spyOn(($ as any).fn, 'scrollTop').mockImplementation(function (this: any, value?: number) {
      if (value === undefined) return 200;

      scrolledTo.push(value);

      return this;
    });

    anchorScroll('.anchor', jest.fn());

    expect(scrolledTo).toEqual([]);
  });

  it('puts the element back on screen when the callback scrolled the window', () => {
    document.body.innerHTML = '<div class="anchor"></div>';

    jest.spyOn(($ as any).fn, 'offset').mockImplementation(() => ({ top: 500, left: 0 }));

    let scrollTop = 200;
    const scrolledTo: number[] = [];
    jest.spyOn(($ as any).fn, 'scrollTop').mockImplementation(function (this: any, value?: number) {
      if (value === undefined) return scrollTop;

      scrolledTo.push(value);

      return this;
    });

    anchorScroll('.anchor', () => (scrollTop = 400));

    expect(scrolledTo).toEqual([200]);
  });

  // The browser's scroll anchoring may already have scrolled along with the element; a write would also cut a smooth scroll short.
  it('does not scroll when the browser kept the element in place on screen', () => {
    document.body.innerHTML = '<div class="anchor"></div>';

    const tops = [500, 800];
    const scrollTops = [200, 500];
    jest.spyOn(($ as any).fn, 'offset').mockImplementation(() => ({ top: tops.shift(), left: 0 }));

    const scrolledTo: number[] = [];
    jest.spyOn(($ as any).fn, 'scrollTop').mockImplementation(function (this: any, value?: number) {
      if (value === undefined) return scrollTops.shift();

      scrolledTo.push(value);

      return this;
    });

    anchorScroll('.anchor', jest.fn());

    expect(scrolledTo).toEqual([]);
  });
});
