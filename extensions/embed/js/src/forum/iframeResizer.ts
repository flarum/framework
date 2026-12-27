import app from 'flarum/forum/app';
import { extend, override } from 'flarum/common/extend';
import Stream from 'flarum/common/utils/Stream';

/**
 * How far the parent page has scrolled past the top of the iframe.
 */
export function parentTop(): number {
  const info = app.pageInfo();

  return Math.max(0, (info.scrollTop ?? 0) - (info.offsetTop ?? 0));
}

/**
 * On wider screens a full-screen composer is as tall as the iframe, so moving
 * it down would push its submit button out of the iframe.
 */
export function composerTop(): number {
  return app.screen() === 'phone' ? parentTop() : 0;
}

/**
 * Wire up iframe-resizer's content-window side so the parent page can size the
 * iframe to fit the discussion, and reposition modals/composer relative to the
 * parent's scroll position.
 *
 * This is verified in a real iframe via the browser harness — it can't be
 * exercised in jsdom (no parent frame, no layout).
 */
export default function setupIframeResizer(): void {
  app.pageInfo = Stream({});

  // Composer is code-split (and ModalManager may be in future), so extend both
  // by string path — the callback binds once each component's chunk loads.
  extend('flarum/common/components/ModalManager', 'show', function (this: any) {
    this.$().css('top', parentTop());
  });
  override('flarum/forum/components/Composer', 'viewportTop', composerTop);

  window.iFrameResizer = {
    readyCallback() {
      window.parentIFrame.getPageInfo(app.pageInfo);
    },
  };
}
