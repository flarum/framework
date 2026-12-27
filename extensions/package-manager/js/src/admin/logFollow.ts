/**
 * How close to the bottom of the log still counts as "at the bottom": about
 * one line, so a nudge of the wheel or a rounding pixel never stops the log
 * following.
 */
export const NEAR_BOTTOM = 24;

export interface ScrollBox {
  scrollTop: number;
  scrollHeight: number;
  clientHeight: number;
}

export function atBottom(box: ScrollBox): boolean {
  return box.scrollHeight - box.scrollTop - box.clientHeight <= NEAR_BOTTOM;
}

export function newLinesBelow(following: boolean, seen: number, lines: number): boolean {
  return !following && lines > seen;
}
