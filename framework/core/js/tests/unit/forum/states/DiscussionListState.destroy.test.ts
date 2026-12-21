import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import { jest } from '@jest/globals';
import DiscussionListState from '../../../../src/forum/states/DiscussionListState';
import Discussion from '../../../../src/common/models/Discussion';
import { makeDiscussion } from '../../../factory';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

beforeEach(() => {
  app.store.data = {};
});

/**
 * Every list state subscribes to a module-level emitter for discussion
 * deletions. A state that is dropped (for example on each visit to a user's
 * Discussions tab) must be able to unsubscribe, or the emitter keeps it, its
 * pages and their models reachable, and every deletion still runs on it.
 */
describe('DiscussionListState.destroy()', () => {
  function listWith(discussion: Discussion): DiscussionListState {
    const state = new DiscussionListState({});
    (state as any).pages = [{ number: 0, items: [discussion] }];
    return state;
  }

  test('a destroyed list no longer receives deletions', () => {
    const discussion = app.store.pushObject<Discussion>(makeDiscussion({ id: '1' }))!;
    const live = listWith(discussion);
    const dropped = listWith(discussion);
    const deleteSpy = jest.spyOn(dropped, 'deleteDiscussion');

    dropped.destroy();
    live.removeDiscussion(discussion);

    expect(deleteSpy).not.toHaveBeenCalled();
    expect(live.getPages()[0].items).toHaveLength(0);
    expect(dropped.getPages()[0].items).toHaveLength(1);

    live.destroy();
  });

  test('destroying one list leaves the others subscribed', () => {
    const discussion = app.store.pushObject<Discussion>(makeDiscussion({ id: '1' }))!;
    const first = listWith(discussion);
    const second = listWith(discussion);

    first.destroy();
    first.removeDiscussion(discussion);

    expect(second.getPages()[0].items).toHaveLength(0);

    second.destroy();
  });
});
