/**
 * How close to the bottom of the log still counts as "at the bottom": about
 * one line, so a nudge of the wheel or a rounding pixel never stops the log
 * following.
 */
export declare const NEAR_BOTTOM = 24;
export interface ScrollBox {
    scrollTop: number;
    scrollHeight: number;
    clientHeight: number;
}
export declare function atBottom(box: ScrollBox): boolean;
export declare function newLinesBelow(following: boolean, seen: number, lines: number): boolean;
