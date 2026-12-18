/**
 * The `anchorScroll` utility saves the scroll position relative to an element,
 * and then restores it after a callback has been run.
 *
 * This is useful if a redraw will change the page's content above the viewport.
 * Normally doing this will result in the content in the viewport being pushed
 * down or pulled up. By wrapping the redraw with this utility, the scroll
 * position can be anchor to an element that is in or below the viewport, so
 * the content in the viewport will stay the same.
 *
 * @param {string | HTMLElement | SVGElement | Element} element The element to anchor the scroll position to.
 * @param {() => void} callback The callback to run that will change page content.
 */
export default function anchorScroll(element, callback) {
  const $window = $(window);
  const before = $(element).offset();

  // Nothing on the page to hold in place: a post stream the reader has
  // already left, for instance. The callback still has to run.
  if (!before) {
    callback();
    return;
  }

  const relativeScroll = before.top - $window.scrollTop();

  callback();

  const after = $(element).offset();

  // Only when the element moved on screen: a needless write can throw off momentum scrolling on iOS and cuts a
  // smooth scroll short, and the browser's own scroll anchoring may already have made up for the move.
  if (after && Math.abs(after.top - $window.scrollTop() - relativeScroll) >= 1) {
    $window.scrollTop(after.top - relativeScroll);
  }
}
