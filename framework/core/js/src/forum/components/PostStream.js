import app from '../../forum/app';
import Component from '../../common/Component';
import ScrollListener from '../../common/utils/ScrollListener';
import LoadingPost from './LoadingPost';
import ReplyPlaceholder from './ReplyPlaceholder';
import Button from '../../common/components/Button';
import ItemList from '../../common/utils/ItemList';
import PostType from './PostType';

const timeGapHeight = (item) => $(item).children('.PostStream-timeGap').outerHeight(true) || 0;

function postFadeIn(vnode) {
  $(vnode.dom).addClass('fadeIn');
  // 500 is the duration of the fadeIn CSS animation + 100ms,
  // so the animation has time to complete
  setTimeout(() => $(vnode.dom).removeClass('fadeIn'), 500);
}

/**
 * The `PostStream` component displays an infinitely-scrollable wall of posts in
 * a discussion. Posts that have not loaded will be displayed as placeholders.
 *
 * ### Attrs
 *
 * - `discussion`
 * - `stream`
 * - `targetPost`
 * - `onPositionChange`
 */
export default class PostStream extends Component {
  oninit(vnode) {
    super.oninit(vnode);

    this.discussion = this.attrs.discussion;
    this.stream = this.attrs.stream;

    this.scrollListener = new ScrollListener(this.onscroll.bind(this));
    this.lastScrollTop = undefined;
    this.lastScrollAdjustment = this.stream.scrollAdjustment;
    this.scrollDirection = 0;

    /**
     * The height each rendered placeholder was first given, by post ID, so
     * that it doesn't resize on screen before its post arrives.
     */
    this.placeholderHeights = {};
  }

  view() {
    let lastTime;

    const viewingEnd = this.stream.viewingEnd();
    const posts = this.stream.posts();
    const postIds = this.discussion.postIds();
    const placeholderHeights = {};
    let estimatedHeight;

    const items = posts.map((post, i) => {
      let content;
      const attrs = { 'data-index': this.stream.visibleStart + i };

      if (post) {
        const time = post.createdAt();
        content = <PostType post={post} />;

        attrs.key = 'post' + post.id();
        attrs.oncreate = postFadeIn;
        attrs['data-time'] = time.toISOString();
        attrs['data-number'] = post.number();
        attrs['data-id'] = post.id();
        attrs['data-type'] = post.contentType();

        // If the post before this one was more than 4 days ago, we will
        // display a 'time gap' indicating how long it has been in between
        // the posts.
        const dt = time - lastTime;

        if (dt > 1000 * 60 * 60 * 24 * 4) {
          content = [
            <div className="PostStream-timeGap">
              <span>{app.translator.trans('core.forum.post_stream.time_lapsed_text', { period: dayjs().add(dt, 'ms').fromNow(true) })}</span>
            </div>,
            content,
          ];
        }

        lastTime = time;
      } else {
        const id = postIds[this.stream.visibleStart + i];

        if (!(id in this.placeholderHeights)) {
          if (estimatedHeight === undefined) estimatedHeight = this.estimatePostHeight();
          this.placeholderHeights[id] = estimatedHeight;
        }

        placeholderHeights[id] = this.placeholderHeights[id];

        attrs.key = 'post' + id;

        // A post replacing a placeholder of about its height moves less on screen.
        content = <LoadingPost style={placeholderHeights[id] ? { minHeight: placeholderHeights[id] + 'px' } : undefined} />;
      }

      const postStreamElement = (
        <div className="PostStream-item" role="article" {...attrs}>
          {content}
        </div>
      );

      const afterFirstPostItems =
        post && post.id() === this.discussion.data.relationships.firstPost?.data?.id ? this.afterFirstPostItems().toArray() : [];

      // Not called for a post that hasn't loaded yet: there is nothing to
      // decide with, and the placeholder is replaced moments later anyway.
      const afterPostItems = post ? this.afterPostItems(post, this.stream.visibleStart + i).toArray() : [];

      if (afterFirstPostItems.length === 0 && afterPostItems.length === 0) {
        return postStreamElement;
      }

      const siblings = [postStreamElement];

      if (afterFirstPostItems.length > 0) {
        siblings.push(
          <div className="PostStream-item PostStream-afterFirstPost" key="afterFirstPost">
            {afterFirstPostItems}
          </div>
        );
      }

      if (afterPostItems.length > 0) {
        siblings.push(
          <div className="PostStream-item PostStream-afterPost" key="afterPost">
            {afterPostItems}
          </div>
        );
      }

      return m.fragment({ ...attrs }, siblings);
    });

    if (!viewingEnd && posts[this.stream.visibleEnd - this.stream.visibleStart - 1]) {
      items.push(
        <div className="PostStream-loadMore" key="loadMore" role="article">
          <Button className="Button" onclick={this.stream.loadNext.bind(this.stream)}>
            {app.translator.trans('core.forum.post_stream.load_more_button')}
          </Button>
        </div>
      );
    }

    // Allow extensions to add items to the end of the post stream.
    if (viewingEnd) {
      items.push(...this.endItems().toArray());
    }

    this.placeholderHeights = placeholderHeights;

    // The space of the posts unloaded above the window: unloading them moves nothing on screen.
    if (this.stream.keptSpace) {
      items.unshift(<div className="PostStream-space" key="space" style={{ height: this.stream.keptSpace + 'px' }} />);
    }

    return (
      <div className="PostStream" role="feed" aria-live="off" aria-busy={this.stream.pagesLoading ? 'true' : 'false'}>
        {items}
      </div>
    );
  }

  /**
   * The median height of the posts on the page, or 0 before any has rendered.
   * The median, so that one very tall post doesn't inflate every placeholder.
   *
   * @returns {number}
   */
  estimatePostHeight() {
    if (!this.element) return 0;

    const heights = Array.from(this.element.querySelectorAll('.PostStream-item[data-number] > .Post'), (post) => post.offsetHeight).sort(
      (a, b) => a - b
    );
    const middle = heights.length / 2;

    if (!heights.length) return 0;

    return Math.round(Number.isInteger(middle) ? (heights[middle - 1] + heights[middle]) / 2 : heights[Math.floor(middle)]);
  }

  /**
   * @returns {ItemList<import('mithril').Children>}
   */
  afterFirstPostItems() {
    const items = new ItemList();

    return items;
  }

  /**
   * Items to render after any one post in the stream.
   *
   * Called once per loaded post, so the item list must be built from the
   * arguments rather than from state: returning the same content for every
   * post renders it after every post.
   *
   * @param {import('../../common/models/Post').default} post
   * @param {number} index The post's index in the discussion, not in the
   *                       loaded page -- the same number as `data-index`.
   * @returns {ItemList<import('mithril').Children>}
   */
  afterPostItems(post, index) {
    const items = new ItemList();

    return items;
  }

  /**
   * Items rendered after the last post, only while the last post is within
   * the loaded window. Includes the reply placeholder as `reply` at priority
   * -100 for guests and users who can reply, so check `has('reply')` before
   * moving it. Each item must have a `key`: they render among the stream's
   * keyed posts.
   *
   * @returns {ItemList<import('mithril').Children>}
   */
  endItems() {
    const items = new ItemList();

    if (!app.session.user || this.discussion.canReply()) {
      items.add(
        'reply',
        <div className="PostStream-item" key="reply" role="article" data-index={this.stream.count()} oncreate={postFadeIn}>
          <ReplyPlaceholder discussion={this.discussion} />
        </div>,
        -100
      );
    }

    return items;
  }

  onbeforeupdate(vnode) {
    super.onbeforeupdate(vnode);

    // A correction still waiting for the last redraw's microtask goes first: this redraw measures anew.
    this.restoreReaderPosition();

    const ids = this.discussion.postIds();
    const drawn = new Set(ids.slice(this.stream.visibleStart, this.stream.visibleEnd));

    // A jump starts a new window; reset() dropped its kept space.
    if (!this.stream.paused) this.keepSpaceOfUnloadedPosts(ids, drawn);

    // A jump moves the reader on purpose, and settling keeps its target in place, unless that post doesn't exist.
    const settlingInPlace = this.settling && this.$settlingTargetItem()?.length;
    this.readerAnchor = this.stream.keepReaderInPlace && !this.stream.paused && !settlingInPlace ? this.itemOnScreen(ids, drawn) : null;
    this.stream.keepReaderInPlace = false;

    // Once the whole redraw is done, after the posts' own hooks (Mithril runs ours before theirs), before the
    // browser draws. Queued here, not in onupdate, so a skipped update leaves no stale anchor behind.
    if (this.readerAnchor) queueMicrotask(() => this.restoreReaderPosition());
  }

  onupdate(vnode) {
    super.onupdate(vnode);

    this.triggerScroll();
    this.observeNewPostItems();

    if (this.stream.pageArrived) {
      this.stream.pageArrived = false;
      clearTimeout(this.pageArrivedTimeout);
      // After the throttle of loadNext() and loadPrevious().
      this.pageArrivedTimeout = setTimeout(() => this.loadPastPageEnds(), 300);
    }
  }

  oncreate(vnode) {
    super.oncreate(vnode);

    this.triggerScroll();
    this.setupScrollAnchoring();

    // This is wrapped in setTimeout due to the following Mithril issue:
    // https://github.com/lhorie/mithril.js/issues/637
    setTimeout(() => this.scrollListener.start());
  }

  onremove(vnode) {
    super.onremove(vnode);

    this.scrollListener.stop();
    this.cleanupScrollAnchoring();
    clearTimeout(this.calculatePositionTimeout);
    clearTimeout(this.pageArrivedTimeout);
  }

  /**
   * Measure the posts this redraw unloads above the window while they are
   * still drawn, and keep their space. By the post ID drawn in the DOM: a post
   * deleted or added since shifts the indexes. A deleted post keeps its space,
   * so deleting it moves no one.
   *
   * @param {string[]} ids
   * @param {Set<string>} drawn The IDs this redraw draws.
   */
  keepSpaceOfUnloadedPosts(ids, drawn) {
    const stream = this.stream;

    // Posts drawn again take their own space back; at the top of the discussion only deleted posts' space would be left.
    for (const [id, height] of stream.keptHeights) {
      if (drawn.has(id) || !stream.visibleStart) {
        stream.keptSpace -= height;
        stream.keptHeights.delete(id);
      }
    }

    // A window that doesn't scroll, such as an iframe sized to its content, sends no scroll events to draw them back.
    if (!this.element || $(window).scrollTop() <= 0) return;

    const items = this.element.querySelectorAll('.PostStream-item[data-index]');

    for (let i = 0; i + 1 < items.length; i++) {
      const id = this.postIdOf(items[i], ids);

      // Drawing kept posts on screen leaves the old window below the new one.
      if (drawn.has(id) || ids.indexOf(id) >= stream.visibleStart) break;

      // Item to item, so it covers the items extensions add after a post. A time gap counts with the post above it:
      // the first post drawn shows none, so the gap comes and goes with the post before it.
      const next = items[i + 1];
      const height = next.getBoundingClientRect().top - items[i].getBoundingClientRect().top - timeGapHeight(items[i]) + timeGapHeight(next);

      stream.keptSpace += height - (stream.keptHeights.get(id) ?? 0);
      stream.keptHeights.set(id, height);
    }
  }

  /**
   * A reader at the top or the end of the page can't scroll on, so no scroll
   * event loads the posts past it. Not in a window as tall as its page, such as
   * an embed's: always at both ends, it would load page after page.
   */
  loadPastPageEnds() {
    const { stream } = this;
    const top = $(window).scrollTop();
    const below = $(document).height() - $(window).height() - top;

    if (top <= 0) {
      if (below > 0 && stream.visibleStart > 0) this.scrollListener.loop();
    } else if (below < 300 && stream.visibleEnd < stream.count() && !stream.paused && !stream.pagesLoading) {
      // Only the next page: near both edges of the window, the listener would load and unload forever.
      requestAnimationFrame(() => stream.loadNext());
    }
  }

  /**
   * Whether the kept space reaches below the header, so that no post is at the
   * top of the screen.
   *
   * @return {boolean}
   */
  inKeptSpace() {
    const space = this.stream.keptSpace && this.element?.querySelector('.PostStream-space');

    return !!space && space.getBoundingClientRect().bottom > this.getMarginTop();
  }

  /**
   * The reader scrolled into the kept space (a fling, a tap on the status bar,
   * a scrollbar drag): draw the posts kept there. They take exactly the space
   * they left, so the reader stays where they are without a scroll write,
   * unless their height has changed since.
   */
  drawKeptPostsOnScreen() {
    const stream = this.stream;
    const loadCount = stream.constructor.loadCount;
    const ids = this.discussion.postIds();
    let distance = this.element.querySelector('.PostStream-space').getBoundingClientRect().bottom - this.getMarginTop();

    let index = stream.visibleStart;
    while (distance > 0 && stream.keptHeights.has(ids[index - 1])) distance -= stream.keptHeights.get(ids[--index]);

    // Only deleted posts' space is on screen: nothing to draw.
    if (index === stream.visibleStart) return;

    let start = index;
    while (start > index - loadCount / 2 && stream.keptHeights.has(ids[start - 1])) start--;
    // Posts still on screen stay, as in a window taller than two pages of posts.
    const onScreen = Array.from(this.element.querySelectorAll('.PostStream-item[data-index]')).filter(
      (item) => item.getBoundingClientRect().top < $(window).height()
    ).length;
    const end = stream.sanitizeIndex(Math.max(start + loadCount * 2, onScreen && stream.visibleStart + onScreen));

    // Kept posts after the new window end up below the reader, where no space is kept.
    for (const id of ids.slice(end, stream.visibleStart)) {
      stream.keptSpace -= stream.keptHeights.get(id) ?? 0;
      stream.keptHeights.delete(id);
    }

    stream.visibleStart = start;
    stream.visibleEnd = end;
    const scrollY = $(window).scrollTop();
    m.redraw.sync();

    // Their height can have changed since, as after a rotation. A post's own time gap is in the space of the post above it.
    const item = this.element.querySelector(`.PostStream-item[data-id="${ids[index]}"]`);
    if (item) this.readerAnchor = { item, id: ids[index], edge: 'top', at: this.getMarginTop() + distance - timeGapHeight(item), scrollY };
    this.restoreReaderPosition();

    // Kept posts were drawn, so the store has them, unless a request failed or something removed them.
    if (stream.posts().includes(null)) stream.loadPage(start, end);
  }

  /**
   * The ID of the post an item shows. A placeholder has no `data-id`; its index
   * still matches unless a post was deleted since it was drawn.
   *
   * @param {Element} item
   * @param {string[]} ids
   * @return {string}
   */
  postIdOf(item, ids) {
    return item.dataset.id ?? ids[item.dataset.index];
  }

  /**
   * The first item at least partly below the header that this redraw keeps,
   * and where it is on screen.
   *
   * @param {string[]} ids
   * @param {Set<string>} drawn
   */
  itemOnScreen(ids, drawn) {
    const marginTop = this.getMarginTop();
    const scrollY = $(window).scrollTop();
    let above = null;

    for (const item of this.element.querySelectorAll('.PostStream-item[data-index]')) {
      const id = this.postIdOf(item, ids);

      // Not one this redraw unloads: there would be nothing left to measure.
      if (!drawn.has(id)) continue;

      const { top, bottom } = item.getBoundingClientRect();

      // A placeholder reaching above the header grows into its post there: keep the post below it in place instead.
      if (bottom > marginTop && (top >= marginTop || item.dataset.number)) return { item, id, edge: 'top', at: top, scrollY };

      above = { item, id, edge: 'bottom', at: bottom, scrollY };
    }

    // Reading below the last post (the reply placeholder, end items): its bottom moves with them.
    return above;
  }

  /**
   * Scroll by as much as the redraw moved the item that was on screen, and
   * count that as the stream's own scrolling.
   */
  restoreReaderPosition() {
    const anchor = this.readerAnchor;
    this.readerAnchor = null;
    if (!anchor || !this.element?.isConnected) return;

    // An item an extension adds after a post turns it into a fragment: a new element for the same post.
    const item = anchor.item.isConnected ? anchor.item : this.element.querySelector(`.PostStream-item[data-id="${anchor.id}"]`);
    const moved = item ? item.getBoundingClientRect()[anchor.edge] - anchor.at : 0;
    const correction = Math.abs(moved) >= 1 ? moved : 0;
    const y = $(window).scrollTop();

    // What the browser moved itself during the redraw (anchoring, a clamp), plus ours: iOS reports a scrollBy frames later.
    this.stream.scrollAdjustment += y - anchor.scrollY + correction;

    // Only when it moved: a needless write cuts momentum and smooth scrolls short.
    if (!correction) return;

    // Relative, because iOS adds it to where it really is, while an absolute position drops what it scrolled during
    // the redraw. But once the browser moved the page itself (a shorter page cut off at its end), its position is no
    // base; and Safari before iOS 27 (which brought scroll anchoring) can drop a scrollBy during momentum.
    if (Math.abs(y - anchor.scrollY) >= 1 || !window.CSS?.supports('overflow-anchor', 'auto')) $(window).scrollTop(y + correction);
    else window.scrollBy(0, correction);
  }

  /**
   * Start scrolling, if appropriate, to a newly-targeted post.
   */
  triggerScroll() {
    if (!this.stream.needsScroll) return;

    const target = this.stream.targetPost;
    this.stream.needsScroll = false;

    if ('number' in target) {
      this.scrollToNumber(target.number, this.stream.animateScroll);
    } else if ('index' in target) {
      this.scrollToIndex(target.index, this.stream.animateScroll, target.reply);
    }
  }

  /**
   *
   * @param {number} top
   */
  onscroll(top = window.scrollY) {
    // Before loading pages: they would load next to the drawn posts, far from the reader.
    if (!this.stream.paused && this.inKeptSpace()) this.drawKeptPostsOnScreen();

    const readerDelta = top - this.lastScrollTop - (this.stream.scrollAdjustment - this.lastScrollAdjustment);
    this.lastScrollTop = top;
    this.lastScrollAdjustment = this.stream.scrollAdjustment;

    // A jump that hasn't settled isn't the reader scrolling: fetching pages
    // ahead of it would only fetch pages they may never scroll to.
    if (this.settling) this.scrollDirection = 0;
    else if (readerDelta) this.scrollDirection = Math.sign(readerDelta);

    if (this.stream.paused || this.stream.pagesLoading) return;

    this.updateScrubber(top);

    this.loadPostsIfNeeded(top, this.scrollDirection);

    // While the page is settling after a programmatic scroll, layout shifts
    // are still happening (images loading, etc). Skip position/URL updates
    // until settling completes -- endSettling() will call calculatePosition().
    if (this.settling) return;

    // Throttle calculation of our position (start/end numbers of posts in the
    // viewport) to 100ms.
    clearTimeout(this.calculatePositionTimeout);
    this.calculatePositionTimeout = setTimeout(this.calculatePosition.bind(this, top), 100);
  }

  /**
   * Load the next or previous page once that end of the stream comes near the
   * viewport.
   *
   * @param {number} top
   * @param {number} direction Which way the reader is scrolling (1 down, -1 up,
   *                           0 neither); pages that way load several viewports early.
   */
  loadPostsIfNeeded(top = window.scrollY, direction = 0) {
    const marginTop = this.getMarginTop();
    const viewportHeight = $(window).height() - marginTop;
    const viewportTop = top + marginTop;
    const viewportBottom = viewportTop + viewportHeight;
    const nearDistance = 300;
    // A page should arrive before the reader reaches it: posts replacing
    // placeholders on screen, or pushing the footer away, shift the layout.
    // On phones, going further than four viewports measured no better; see #5643.
    const aheadDistance = Math.max(nearDistance, viewportHeight * 4);
    const $itemAt = (index) => this.$('.PostStream-item[data-index=' + index + ']');

    // Loading a page may unload the one two pages away on the other side. An
    // early load must leave that side's new edge out of the near distance, or
    // it would load that page straight back, or unload posts on screen.
    const nearEdgeStaysAway = (edgeIndex, distanceOf) => {
      const $edge = $itemAt(edgeIndex);

      return !$edge.length || distanceOf($edge) >= nearDistance;
    };

    if (this.stream.visibleStart > 0) {
      const $item = $itemAt(this.stream.visibleStart);

      if ($item.length) {
        const distance = viewportTop - $item.offset().top;

        if (
          distance < nearDistance ||
          (direction < 0 &&
            distance < aheadDistance &&
            (this.stream.endAfterLoadingPrevious() === this.stream.visibleEnd ||
              nearEdgeStaysAway(this.stream.endAfterLoadingPrevious() - 1, ($edge) => $edge.offset().top + $edge.outerHeight(true) - viewportBottom)))
        ) {
          this.stream.loadPrevious();
        }
      }
    }

    if (this.stream.visibleEnd < this.stream.count()) {
      const $item = $itemAt(this.stream.visibleEnd - 1);

      if ($item.length) {
        const distance = $item.offset().top + $item.outerHeight(true) - viewportBottom;

        if (
          distance < nearDistance ||
          (direction > 0 &&
            distance < aheadDistance &&
            (this.stream.startAfterLoadingNext() === this.stream.visibleStart ||
              nearEdgeStaysAway(this.stream.startAfterLoadingNext(), ($edge) => viewportTop - $edge.offset().top)))
        ) {
          this.stream.loadNext();
        }
      }
    }
  }

  updateScrubber(top = window.scrollY) {
    // No post is on screen: the scrubber would read the end of the discussion. Drawing the kept posts there updates it.
    if (this.inKeptSpace()) return;

    const marginTop = this.getMarginTop();
    const viewportHeight = $(window).height() - marginTop;
    const viewportTop = top + marginTop;

    // Before looping through all of the posts, we reset the scrollbar
    // properties to a 'default' state. These values reflect what would be
    // seen if the browser were scrolled right up to the top of the page,
    // and the viewport had a height of 0.
    const $items = this.$('.PostStream-item[data-index]');
    let visible = 0;
    let period = '';
    let indexFromViewPort = null;

    // Now loop through each of the items in the discussion. An 'item' is
    // either a single post or a 'gap' of one or more posts that haven't
    // been loaded yet.
    $items.each(function () {
      const $this = $(this);
      const top = $this.offset().top;
      const height = $this.outerHeight(true);

      // If this item is above the top of the viewport, skip to the next
      // one. If it's below the bottom of the viewport, break out of the
      // loop.
      if (top + height < viewportTop) {
        return true;
      }
      if (top > viewportTop + viewportHeight) {
        return false;
      }

      // Work out how many pixels of this item are visible inside the viewport.
      // Then add the proportion of this item's total height to the index.
      const visibleTop = Math.max(0, viewportTop - top);
      const visibleBottom = Math.min(height, viewportTop + viewportHeight - top);
      const visiblePost = visibleBottom - visibleTop;

      // We take the index of the first item that passed the previous checks.
      // It is the item that is first visible in the viewport.
      if (indexFromViewPort === null) {
        indexFromViewPort = parseFloat($this.data('index')) + visibleTop / height;
      }

      if (visiblePost > 0) {
        visible += visiblePost / height;
      }

      // If this item has a time associated with it, then set the
      // scrollbar's current period to a formatted version of this time.
      const time = $this.data('time');
      if (time) period = time;
    });

    // If indexFromViewPort is null, it means no posts are visible in the
    // viewport. This can happen, when drafting a long reply post. In that case
    // set the index to the last post.
    this.stream.index = indexFromViewPort !== null ? indexFromViewPort + 1 : this.stream.count();
    this.stream.visible = visible;
    if (period) this.stream.description = app.translator.formatDateTime(dayjs(period), 'core.lib.datetime_formats.scrubber');
  }

  /**
   * Compute which post numbers are currently visible in the viewport, without
   * emitting anything. Pure calculation.
   *
   * @param {number} top
   * @returns {{ startNumber: number|undefined, endNumber: number|undefined }}
   */
  computeVisiblePosition(top = window.scrollY) {
    // Not the first post drawn, far below the reader.
    if (this.inKeptSpace()) return { startNumber: undefined, endNumber: undefined };

    const marginTop = this.getMarginTop();
    const $window = $(window);
    const viewportHeight = $window.height() - marginTop;
    const scrollTop = $window.scrollTop() + marginTop;
    const viewportTop = top + marginTop;

    let startNumber;
    let endNumber;

    this.$('.PostStream-item').each(function () {
      const $item = $(this);
      const itemTop = $item.offset().top;
      const height = $item.outerHeight(true);
      const visibleTop = Math.max(0, viewportTop - itemTop);

      const threeQuartersVisible = visibleTop / height < 0.75;
      const coversQuarterOfViewport = (height - visibleTop) / viewportHeight > 0.25;
      if (startNumber === undefined && (threeQuartersVisible || coversQuarterOfViewport)) {
        startNumber = $item.data('number');
      }

      if (itemTop + height > scrollTop) {
        if (itemTop + height < scrollTop + viewportHeight) {
          if ($item.data('number')) {
            endNumber = $item.data('number');
          }
        } else return false;
      }
    });

    return { startNumber, endNumber };
  }

  /**
   * Resolve a definitive post number from the current settling target. It is
   * emitted in place of the viewport's post when the DOM scan finds no loaded
   * post, or when the page ends before the target could reach the top.
   *
   * Returns undefined when no number can be determined (placeholder targets,
   * reply targets) — callers then keep the viewport's post, if any.
   *
   * @returns {number|undefined}
   */
  resolveTargetStartNumber() {
    const target = this.settlingTarget;
    if (!target) return undefined;

    // A route passes the number as a string; the host compares it with the
    // viewport's numbers.
    if ('number' in target) {
      return Number(target.number) || undefined;
    }

    if ('index' in target && !target.reply) {
      const num = this.$(`.PostStream-item[data-index=${target.index}]`).data('number');
      return num || undefined;
    }

    // { reply: true } — no meaningful post number available
    return undefined;
  }

  /**
   * Emit a position update to the host page. Single path to call onPositionChange.
   *
   * @param {number} startNumber
   * @param {number|undefined} endNumber
   */
  emitPosition(startNumber, endNumber) {
    this.attrs.onPositionChange(startNumber, endNumber, startNumber);
  }

  /**
   * Work out which posts (by number) are currently visible in the viewport, and
   * fire an event with the information.
   *
   * @param {number} top
   * @param {{ fallbackToTarget?: boolean }} options
   *   When `fallbackToTarget` is true and the DOM scan finds no loaded post with
   *   a `data-number`, the settling target's post number is used as the start.
   *   This allows an immediate URL emit right after a programmatic scroll lands,
   *   before async content has finished loading.
   */
  calculatePosition(top = window.scrollY, { fallbackToTarget = false } = {}) {
    let { startNumber, endNumber } = this.computeVisiblePosition(top);

    if ((!startNumber && fallbackToTarget) || this.isTargetBelowPageEnd(top)) {
      startNumber = this.resolveTargetStartNumber() || startNumber;
    }

    if (startNumber) {
      this.emitPosition(startNumber, endNumber);
    }
  }

  /**
   * Get the distance from the top of the viewport to the point at which we
   * would consider a post to be the first one visible.
   *
   * @return {number}
   */
  getMarginTop() {
    const headerId = app.screen() === 'phone' ? '#app-navigation' : '#header';

    return this.$() && $(headerId).outerHeight() + parseInt(this.$().css('margin-top'), 10);
  }

  /**
   * Scroll down to a certain post by number and 'flash' it.
   *
   * @param {number} number
   * @param {boolean} animate
   * @return {JQueryDeferred}
   */
  scrollToNumber(number, animate) {
    const $item = this.$(`.PostStream-item[data-number=${number}]`);

    return this.scrollToItem($item, animate).then(this.flashItem.bind(this, $item));
  }

  /**
   * Scroll down to a certain post by index.
   *
   * @param {number} index
   * @param {boolean} animate
   * @param {boolean} reply Whether or not to scroll to the reply placeholder.
   * @return {JQueryDeferred}
   */
  scrollToIndex(index, animate, reply) {
    const $item = reply ? this.$replyItem() : this.$(`.PostStream-item[data-index=${index}]`);

    this.scrollToItem($item, animate, true, reply);

    if (reply) {
      this.flashItem($item);
    }
  }

  /**
   * The item that reply navigation scrolls to: the reply placeholder, or the
   * last post when an extension has removed it.
   *
   * The placeholder is found by its `data-index`, one past the last post's,
   * because extensions may render items below it.
   *
   * @return {JQuery}
   */
  $replyItem() {
    const $placeholder = this.$(`.PostStream-item[data-index=${this.stream.count()}]`);

    return $placeholder.length ? $placeholder : this.$('.PostStream-item[data-index]').last();
  }

  /**
   * The scroll position that lines the bottom of the reply item up with the
   * top of the composer.
   *
   * @param {JQuery} $item
   * @return {number}
   */
  replyScrollTop($item) {
    return $item.offset().top + $item.height() - $(window).height() + app.composer.computedHeight();
  }

  /**
   * Scroll down to the given post.
   *
   * @param {JQuery} $item
   * @param {boolean} animate
   * @param {boolean} force Whether or not to force scrolling to the item, even
   *     if it is already in the viewport.
   * @param {boolean} reply Whether or not to scroll to the reply placeholder.
   * @return {JQueryDeferred}
   */
  scrollToItem($item, animate, force, reply) {
    const $container = $('html, body').stop(true);
    const index = $item.data('index');

    if ($item.length) {
      const itemTop = $item.offset().top - this.getMarginTop();
      const itemBottom = $item.offset().top + $item.height();
      const scrollTop = $(document).scrollTop();
      const scrollBottom = scrollTop + $(window).height();

      // If the item is already in the viewport, we may not need to scroll.
      // If we're scrolling to the reply placeholder, we'll make sure its
      // bottom will line up with the top of the composer.
      if (force || itemTop < scrollTop || itemBottom > scrollBottom) {
        const top = reply ? this.replyScrollTop($item) : $item.is(':first-child') ? 0 : itemTop;

        if (!animate) {
          $container.scrollTop(top);
        } else if (top !== scrollTop) {
          $container.animate({ scrollTop: top }, 'fast');
        }
      }
    }

    const updateScrubberHeight = () => {
      // We manually set the index because we want to display the index of the
      // exact post we've scrolled to, not just that of the first post within viewport.
      this.updateScrubber();
      if (index !== undefined) this.stream.index = index + 1;
    };

    // If we don't update this before the scroll, the scrubber will start
    // at the top, and animate down, which can be confusing
    updateScrubberHeight();
    this.stream.forceUpdateScrubber = true;

    return Promise.all([$container.promise(), this.stream.loadPromise]).then(() => {
      m.redraw.sync();

      // The stream was removed while the jump was under way.
      if (!this.element.isConnected) return;

      // Rendering post contents will probably throw off our position.
      // To counter this, we'll scroll either:
      //   - To the reply placeholder (aligned with composer top)
      //   - To the top of the page if we're on the first post
      //   - To the top of a post (if that post exists)
      // If the post does not currently exist, it's probably
      // outside of the range we loaded in, so we won't adjust anything,
      // as it will soon be rendered by the "load more" system.
      let itemOffset;
      if (reply) {
        const $placeholder = this.$replyItem();
        if ($placeholder.length) $(window).scrollTop(this.replyScrollTop($placeholder));
      } else if (index === 0) {
        $(window).scrollTop(0);
      } else if ((itemOffset = $(`.PostStream-item[data-index=${index}]`).offset())) {
        $(window).scrollTop(itemOffset.top - this.getMarginTop());
      }

      // Enter "settling" mode. After the initial scroll, asynchronous content
      // (images, embeds, etc.) may cause post elements to resize, shifting the
      // target post out of view. During settling, a ResizeObserver watches for
      // these layout shifts and re-scrolls to the target post synchronously
      // (before the browser paints) so the user never sees the shift.
      //
      // Settling ends when: the user interacts (wheel/touch/key), no resizes
      // occur for 3 seconds (stability), or a 30-second hard timeout elapses.
      // At that point endSettling() calls calculatePosition() to update the URL
      // and scrubber to match the final viewport state.
      //
      // beginSettling tears down any previous settling first, preventing event
      // listener and timer leaks on consecutive programmatic jumps.
      this.beginSettling(this.stream.targetPost);

      // Emit the URL update immediately now that the scroll has landed and the
      // DOM reflects the rendered posts. If all visible items are loading
      // placeholders (no data-number), fallbackToTarget resolves the number
      // directly from the target descriptor. When the page ends before the
      // target could reach the top, the target is named rather than the posts
      // above it, which the reader jumped past: the next page renders them out
      // of the viewport, or on the last page they stay in view above it. Either
      // way the user sees the correct URL without waiting for the stability timer.
      this.calculatePosition(window.scrollY, { fallbackToTarget: true });

      // We want to adjust this again after posts have been loaded in
      // and position adjusted so that the scrubber's height is accurate.
      updateScrubberHeight();

      this.stream.paused = false;
      // Check if we need to load more posts after scrolling.
      this.loadPostsIfNeeded();
    });
  }

  /**
   * Set up a ResizeObserver that watches `.PostStream-item` elements for size
   * changes. During the "settling" phase (after a programmatic scroll), any
   * observed resize triggers an immediate re-scroll to the target post so the
   * viewport stays locked on it while asynchronous content loads.
   */
  setupScrollAnchoring() {
    this.settling = false;
    this.settlingTarget = null;
    this.settlingStabilityTimer = null;
    this.settlingHardTimer = null;
    this.observedElements = new Set();

    this.resizeObserver = new ResizeObserver(() => {
      if (!this.settling) return;

      // Re-scroll synchronously. ResizeObserver callbacks run after layout
      // but before paint, so correcting scrollTop here prevents the user
      // from ever seeing the shifted (wrong) position.
      this.reScrollToTarget();
      this.resetStabilityTimer();
    });

    this.observeNewPostItems();
  }

  /**
   * Re-scroll to the locked target post. Uses the same offset logic as
   * scrollToItem's post-load adjustment. Called synchronously from the
   * ResizeObserver callback so the correction is applied before the browser
   * paints, preventing visible flicker.
   */
  reScrollToTarget() {
    const $item = this.$settlingTargetItem();

    if (!$item || !$item.length) return;

    $(window).scrollTop(this.targetScrollTop($item));
  }

  /**
   * The item that settling keeps in place; empty while it isn't rendered.
   *
   * @return {JQuery|undefined}
   */
  $settlingTargetItem() {
    const target = this.settlingTarget;
    if (!target) return;

    if ('number' in target) {
      return this.$(`.PostStream-item[data-number=${target.number}]`);
    } else if ('index' in target) {
      return target.reply ? this.$replyItem() : this.$(`.PostStream-item[data-index=${target.index}]`);
    }
  }

  /**
   * The scroll position that puts the settling target's item in place.
   *
   * @param {JQuery} $item
   * @return {number}
   */
  targetScrollTop($item) {
    return this.settlingTarget.reply ? this.replyScrollTop($item) : $item.is(':first-child') ? 0 : $item.offset().top - this.getMarginTop();
  }

  /**
   * Whether the page ends before the settling target's post could reach the
   * top of the viewport, leaving it in view below posts it was jumped past.
   *
   * @param {number} top
   * @return {boolean}
   */
  isTargetBelowPageEnd(top) {
    if (!this.settlingTarget || this.settlingTarget.reply) return false;

    const $item = this.$settlingTargetItem();

    return !!$item?.length && top >= $(document).height() - $(window).height() - 1 && top < this.targetScrollTop($item) - 1;
  }

  /**
   * Begin settling mode for the given target. Fully tears down any in-progress
   * settling first to avoid listener and timer leaks on consecutive jumps, then
   * arms fresh listeners and timers.
   *
   * @param {{ number: number }|{ index: number, reply?: boolean }} target
   */
  beginSettling(target) {
    // Tear down any existing settling state without emitting a position update.
    // This prevents orphaned wheel/touchstart/keydown listeners and hanging
    // 30s hard timers when a second jump fires before the first settles.
    this.stopSettlingListeners();
    clearTimeout(this.settlingHardTimer);
    clearTimeout(this.settlingStabilityTimer);

    this.settling = true;
    this.settlingTarget = target;
    this.startSettlingListeners();
    this.resetStabilityTimer();
    this.settlingHardTimer = setTimeout(() => this.endSettling(), 30000);
  }

  /**
   * Register global event listeners that end settling when the user takes
   * control (scrolling, touching, or pressing a key).
   */
  startSettlingListeners() {
    this._onUserInteraction = () => this.endSettling();
    window.addEventListener('wheel', this._onUserInteraction, { passive: true });
    window.addEventListener('touchstart', this._onUserInteraction, { passive: true });
    window.addEventListener('keydown', this._onUserInteraction, { passive: true });
  }

  /**
   * Remove the user-interaction listeners registered by startSettlingListeners.
   */
  stopSettlingListeners() {
    if (!this._onUserInteraction) return;
    window.removeEventListener('wheel', this._onUserInteraction);
    window.removeEventListener('touchstart', this._onUserInteraction);
    window.removeEventListener('keydown', this._onUserInteraction);
    this._onUserInteraction = null;
  }

  /**
   * Reset (or start) the stability timer. If no ResizeObserver callback fires
   * within 3 seconds, we consider the layout stable and exit settling.
   */
  resetStabilityTimer() {
    clearTimeout(this.settlingStabilityTimer);
    this.settlingStabilityTimer = setTimeout(() => this.endSettling(), 3000);
  }

  /**
   * Exit settling mode: stop watching for layout shifts, remove listeners,
   * clear timers, and optionally update the URL/scrubber to match the final viewport.
   *
   * @param {{ updatePosition?: boolean }} options
   *   `updatePosition` defaults to `true` (normal end-of-settling reconciliation).
   *   Pass `false` when called from the unmount path so no stale history entry is
   *   written after the user has already navigated away.
   */
  endSettling({ updatePosition = true } = {}) {
    if (!this.settling) return;
    this.settling = false;
    this.stopSettlingListeners();
    clearTimeout(this.settlingStabilityTimer);
    clearTimeout(this.settlingHardTimer);
    this.settlingStabilityTimer = null;
    this.settlingHardTimer = null;
    if (updatePosition) this.calculatePosition();
    this.settlingTarget = null;
  }

  /**
   * Observe any newly-rendered `.PostStream-item` elements that are not yet
   * tracked. Called on every `onupdate` to pick up items added by infinite
   * scroll or lazy loading.
   */
  observeNewPostItems() {
    if (!this.resizeObserver) return;

    const items = this.element.querySelectorAll('.PostStream-item');

    for (const item of items) {
      if (!this.observedElements.has(item)) {
        this.observedElements.add(item);
        this.resizeObserver.observe(item);
      }
    }
  }

  /**
   * Disconnect the ResizeObserver, end settling mode, and release tracked data.
   * Called from `onremove` to prevent memory leaks.
   *
   * Passes `updatePosition: false` to endSettling so that no history entry is
   * written after the user has already navigated away from this discussion.
   */
  cleanupScrollAnchoring() {
    this.endSettling({ updatePosition: false });
    if (this.resizeObserver) {
      this.resizeObserver.disconnect();
      this.resizeObserver = null;
    }
    if (this.observedElements) {
      this.observedElements.clear();
      this.observedElements = null;
    }
  }

  /**
   * 'Flash' the given post, drawing the user's attention to it.
   *
   * @param {JQuery} $item
   */
  flashItem($item) {
    // This might execute before the fadeIn class has been removed in PostStreamItem's
    // oncreate, so we remove it just to be safe and avoid a double animation.
    $item.removeClass('fadeIn');
    $item.addClass('flash').on('animationend webkitAnimationEnd', (e) => {
      $item.removeClass('flash');
    });
  }
}
