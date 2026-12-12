import { override } from 'flarum/common/extend';
import app from 'flarum/forum/app';
import User from 'flarum/common/models/User';

interface MentionCount {
  mentionCount: number;
  mentionCountRevision: number;
}

const pending = new Map<string, MentionCount>();

export function rememberMentionCount(id: string, count: MentionCount): void {
  const previous = pending.get(id);
  if (!previous || previous.mentionCountRevision < count.mentionCountRevision) pending.set(id, count);
}

/**
 * Keep the newest mention count a user model has been given, whatever order
 * the responses carrying it arrived in.
 *
 * Several responses carry a user's `mentionCount`: a profile read, the users a
 * new post or discussion mentions, an update's `affectedMentionUsers`. The
 * server can answer them in any order, and the store would keep whichever
 * arrived last, so an older profile read could put back a count a later edit
 * had already corrected. Every write of the count raises its
 * `mentionCountRevision`, and the two are always sent together, so a count
 * whose revision is lower than the one the model holds is older and is
 * dropped. The rest of the payload is applied as usual.
 *
 * A count without a revision, or a model without one yet, is taken as before:
 * there is nothing to compare.
 */
export default function keepNewestMentionCount(): void {
  // The store constructs a new user directly, bypassing pushData on the first read.
  override(app.store, 'pushObject', function (original, data) {
    const count = data.type === 'users' && pending.get(data.id);
    if (!count) return original(data);

    pending.delete(data.id);
    const revision = data.attributes?.mentionCountRevision;
    if (typeof revision === 'number' && revision >= count.mentionCountRevision) return original(data);

    return original({ ...data, attributes: { ...data.attributes, ...count } });
  });

  override(User.prototype, 'pushData', function (this: User, original, data) {
    const attributes = 'attributes' in data ? data.attributes : undefined;
    const incoming = attributes?.mentionCountRevision;
    const stored = this.attribute<number | undefined>('mentionCountRevision');

    if (attributes && typeof incoming === 'number' && typeof stored === 'number' && incoming < stored) {
      // Copy rather than edit: the payload belongs to the response, and other
      // code may still read it.
      const rest = { ...attributes };
      delete rest.mentionCount;
      delete rest.mentionCountRevision;

      return original({ ...data, attributes: rest });
    }

    return original(data);
  });
}
