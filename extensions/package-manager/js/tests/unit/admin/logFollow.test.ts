import { NEAR_BOTTOM, atBottom, newLinesBelow } from '../../../src/admin/logFollow';

describe('following the newest log line', () => {
  it('counts the bottom, and about a line short of it, as at the bottom', () => {
    expect(atBottom({ scrollTop: 680, scrollHeight: 1000, clientHeight: 320 })).toBe(true);
    expect(atBottom({ scrollTop: 680 - NEAR_BOTTOM, scrollHeight: 1000, clientHeight: 320 })).toBe(true);
  });

  /* Reading further up stops the log jumping back down under the reader. */
  it('does not count a reader scrolled up as at the bottom', () => {
    expect(atBottom({ scrollTop: 600, scrollHeight: 1000, clientHeight: 320 })).toBe(false);
  });

  it('treats a log shorter than its box as at the bottom', () => {
    expect(atBottom({ scrollTop: 0, scrollHeight: 200, clientHeight: 200 })).toBe(true);
  });

  it('says new lines arrived only once the reader scrolled up and the log grew', () => {
    expect(newLinesBelow(true, 10, 14)).toBe(false);
    expect(newLinesBelow(false, 10, 10)).toBe(false);
    expect(newLinesBelow(false, 10, 11)).toBe(true);
    expect(newLinesBelow(false, 10, 3)).toBe(false);
  });
});
