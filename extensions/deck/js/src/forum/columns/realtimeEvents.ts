import app from 'flarum/forum/app';
import type Discussion from 'flarum/common/models/Discussion';
import type Model from 'flarum/common/Model';
import type { ApiPayload } from 'flarum/common/Store';
import type Post from 'flarum/common/models/Post';
import type { DeckRealtimeEvent } from './DeckColumnType';

/** Event names as flarum/realtime and the bundled extensions broadcast them. */
export const STARTED = 'Flarum\\Discussion\\Event\\Started';
export const POSTED = 'Flarum\\Post\\Event\\Posted';
export const REVISED = 'revisedEvent';
export const LIKED = 'likesMutation';
export const RENAMED = 'discussionRenamed';
export const TAGGED = 'taggedEvent';
export const NOTIFICATION = 'notification';
export const POST_HIDDEN = 'postHidden';
export const POST_RESTORED = 'postRestored';
export const DISCUSSION_HIDDEN = 'discussionHidden';
export const DISCUSSION_RESTORED = 'discussionRestored';
/** Something the member could see has been hidden or deleted: `{ data: { type, id } }` only. */
export const REMOVED = 'removed';
export const LOCKED = 'lockedEvent';
export const STICKIED = 'stickiedEvent';

/**
 * Events that can change which filters a discussion matches without new
 * activity (`is:locked`, `tag:x`, and `is:hidden` for moderators, who still
 * see what they hide), so filtered discussion columns ask the server about
 * that discussion again. Extensions add theirs with
 * `new DeckColumns().membershipEvents(...)`.
 */
export const membershipEvents = new Set<string>([TAGGED, DISCUSSION_HIDDEN, DISCUSSION_RESTORED, LOCKED, STICKIED]);

/**
 * Events about a post. Realtime sends these as the post's *discussion*, with
 * the post itself first in `included`. Others, such as the discussion's first
 * and last posts, can follow it.
 */
export const POST_EVENTS = [POSTED, REVISED, LIKED, POST_HIDDEN, POST_RESTORED];

export function subjectPostId(payload: ApiPayload): string | null {
  return payload.included?.find((item) => item.type === 'posts')?.id ?? null;
}

export function subjectPost(name: string, payload: ApiPayload): Post | null {
  const id = POST_EVENTS.includes(name) ? subjectPostId(payload) : null;

  return (id && app.store.getById<Post>('posts', id)) || null;
}

/** A to-one relationship's id straight from the model's data, without needing the related model loaded. */
export function relatedId(model: Model, relationship: string): string | null {
  return (model.data as any)?.relationships?.[relationship]?.data?.id ?? null;
}

export function postOf(event: DeckRealtimeEvent): Post | null {
  return event.post;
}

export function discussionOf(event: DeckRealtimeEvent): Discussion | null {
  return event.discussion;
}
