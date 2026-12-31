import app from 'flarum/forum/app';
import { extend, override } from 'flarum/common/extend';
import PostStreamState from 'flarum/forum/states/PostStreamState';

/**
 * Remove the first post from a rendered PostStream vdom. Used when the
 * `hideFirstPost` route param is set, so the embed can show only the replies.
 */
export function hideFirstPost(vdom: { children: any[] }): void {
  if (vdom.children[0]?.attrs?.['data-number'] === 1) {
    vdom.children.splice(0, 1);
  }
}

/**
 * When replying inside the embed iframe, the iframe itself doesn't scroll
 * (iframe-resizer expands it to fit its content), so ask the parent frame to
 * scroll to the reply position instead. No-op outside an iframe or when the
 * composer isn't full screen.
 */
export function scrollParentToReply(offsetTop: number): void {
  if ('parentIFrame' in window && app.composer.isFullScreen()) {
    window.parentIFrame.scrollToOffset(0, offsetTop);
  }
}

/**
 * The index the loaded window should start at after loading the next page
 * of posts in an embed. A frame sized to its content by iframe-resizer
 * doesn't scroll itself, so the stream can't keep the reader's place when
 * it unloads the posts two pages back, and scrolling back up never loads
 * them again. Keep every loaded post while the parent frame resizes us;
 * a frame that scrolls on its own keeps the usual unloading.
 */
export function startAfterLoadingNext(visibleStart: number, original: () => number): number {
  return 'parentIFrame' in window ? visibleStart : original();
}

export default function extendPostStream(): void {
  // Read `hideFirstPost` from the address the embed was opened with. The
  // route can't be asked: it resolves a tick after the app mounts. And it
  // must be read now: scrolling rewrites the address without it. PostStream
  // is code-split, so extend it by string path; the callback runs once the
  // component's chunk has loaded.
  if (new URLSearchParams(window.location.search).get('hideFirstPost')) {
    extend('flarum/forum/components/PostStream', 'view', (vdom: any) => hideFirstPost(vdom));
  }

  // 2.x routes reply navigation through PostStream.scrollToItem (the component
  // method that still has DOM access and receives the `reply` flag), rather
  // than the old PostStream.goToNumber. PostStream is lazily loaded, so use the
  // string-path form of extend() to defer until the chunk is available.
  extend('flarum/forum/components/PostStream', 'scrollToItem', function (this: any, _result: unknown, ...args: unknown[]) {
    // scrollToItem($item, animate, force, reply) — the 4th arg flags a reply.
    const reply = args[3];

    if (reply) {
      const $reply = this.$replyItem();

      if ($reply.length) {
        scrollParentToReply($reply.offset().top);
      }
    }
  });

  override(PostStreamState.prototype, 'startAfterLoadingNext', function (this: PostStreamState, original: () => number) {
    return startAfterLoadingNext(this.visibleStart, original);
  });
}
