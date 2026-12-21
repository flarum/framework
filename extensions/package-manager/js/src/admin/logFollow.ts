/**
 * How close to the bottom of the log still counts as "at the bottom": about
 * one line, so a nudge of the wheel or a rounding pixel never stops the log
 * following.
 */
export const NEAR_BOTTOM = 24;

/** The parts of a scrolled box this needs; a plain object in tests. */
export interface ScrollBox {
  scrollTop: number;
  scrollHeight: number;
  clientHeight: number;
}

/** Whether the newest line is in view, or near enough. */
export function atBottom(box: ScrollBox): boolean {
  return box.scrollHeight - box.scrollTop - box.clientHeight <= NEAR_BOTTOM;
}

/**
 * Whether to say new lines arrived below: only once the reader has scrolled
 * up (stopped following) and the log has grown since. A shorter log is a new
 * run, which never counts.
 */
export function newLinesBelow(following: boolean, seen: number, lines: number): boolean {
  return !following && lines > seen;
}
