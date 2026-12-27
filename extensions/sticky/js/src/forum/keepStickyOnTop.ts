import app from 'flarum/forum/app';
import { override } from 'flarum/common/extend';
import type Discussion from 'flarum/common/models/Discussion';
import DiscussionListState from 'flarum/forum/states/DiscussionListState';

/** A tag can name its own default sort, which its page then asks for by name. */
function sortIsTagDefault(list: DiscussionListState, slug: unknown): boolean {
  if (typeof slug !== 'string') return false;

  const sort = list.currentSort();
  const sortMap = list.sortMap();

  return app.store.all('tags').some((tag) => {
    const defaultSort = tag.attribute<string | null>('defaultSort');

    return (
      !!defaultSort &&
      list.sortValue(sortMap[defaultSort]) === sort &&
      tag.attribute<string>('slug')?.localeCompare(slug, undefined, { sensitivity: 'base' }) === 0
    );
  });
}

/** Not `Discussion.isUnread()`, which says nothing is unread to a guest, or in a discussion with no visible comments. */
function isUnreadToApi(discussion: Discussion): boolean {
  const lastPostedAt = discussion.lastPostedAt();
  const lastRead = discussion.lastReadPostNumber();
  const lastPost = discussion.lastPostNumber();

  if (!lastPostedAt || lastPostedAt <= (app.session.user?.markedAllAsReadAt() ?? new Date(0))) return false;

  return lastRead == null || lastPost == null || lastRead < lastPost;
}

/**
 * Which stickied discussions the API pins to the top of a list. The rules are
 * those of `PinStickiedDiscussionsToTop`, and have to be kept in step with it.
 *
 * One can't be told from here: a filter that is a `RefineFilterInterface` on
 * the server doesn't stop pinning there, but counts as any other filter here.
 */
export function pinnedStickies(list: DiscussionListState): 'all' | 'unread' | 'none' {
  const filters = list.activeFilters();
  const keys = Object.keys(filters);

  if (keys.length) {
    // `-tag`, every tag but one, is the same filter to the server.
    if (keys.length > 1 || !['tag', '-tag'].includes(keys[0])) return 'none';

    return !list.currentSort() || sortIsTagDefault(list, filters.tag) ? 'all' : 'none';
  }

  if (list.currentSort() || !app.forum.attribute<boolean>('pinStickyOnAllDiscussions')) return 'none';

  return app.forum.attribute<boolean>('onlyStickyUnreadDiscussions') ? 'unread' : 'all';
}

export default function keepStickyOnTop() {
  override(DiscussionListState.prototype, 'isPinned', function (this: DiscussionListState, original, discussion: Discussion) {
    if (original(discussion)) return true;
    if (!discussion.attribute<boolean>('isSticky')) return false;

    const pinned = pinnedStickies(this);

    return pinned === 'all' || (pinned === 'unread' && isUnreadToApi(discussion));
  });
}
