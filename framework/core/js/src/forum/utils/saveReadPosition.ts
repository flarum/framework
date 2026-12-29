import app from '../../forum/app';
import type Discussion from '../../common/models/Discussion';

/**
 * Mark a discussion as read up to a post, which also reads the notifications
 * about the posts up to there.
 */
export default async function saveReadPosition(discussion: Discussion, number: number): Promise<void> {
  await app.notifications.withCounts(() => discussion.save({ lastReadPostNumber: number }));
}
