/**
 * How far the parent page has scrolled past the top of the iframe.
 */
export declare function parentTop(): number;
/**
 * On wider screens a full-screen composer is as tall as the iframe, so moving
 * it down would push its submit button out of the iframe.
 */
export declare function composerTop(): number;
/**
 * Wire up iframe-resizer's content-window side so the parent page can size the
 * iframe to fit the discussion, and reposition modals/composer relative to the
 * parent's scroll position.
 *
 * This is verified in a real iframe via the browser harness — it can't be
 * exercised in jsdom (no parent frame, no layout).
 */
export default function setupIframeResizer(): void;
