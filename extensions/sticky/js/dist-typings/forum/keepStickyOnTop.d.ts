import DiscussionListState from 'flarum/forum/states/DiscussionListState';
/**
 * Which stickied discussions the API pins to the top of a list. The rules are
 * those of `PinStickiedDiscussionsToTop`, and have to be kept in step with it.
 *
 * One can't be told from here: a filter that is a `RefineFilterInterface` on
 * the server doesn't stop pinning there, but counts as any other filter here.
 */
export declare function pinnedStickies(list: DiscussionListState): 'all' | 'unread' | 'none';
export default function keepStickyOnTop(): void;
