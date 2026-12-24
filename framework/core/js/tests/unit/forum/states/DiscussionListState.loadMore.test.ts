import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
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
 * A list of two discussions per page, loaded from a "server" whose order can
 * change between two requests, as it does when someone posts.
 */
class TestState extends DiscussionListState {
  public server: Discussion[] = [];

  protected loadPage(page: number = 1): Promise<any> {
    const start = (page - 1) * 2;
    const links = {
      ...(this.server.length > start + 2 ? { next: 'next' } : {}),
      ...(start > 0 ? { prev: 'prev' } : {}),
    };

    return Promise.resolve(Object.assign(this.server.slice(start, start + 2), { payload: { links, meta: {} } }));
  }

  /** Someone posts in the discussion: the server now lists it first. */
  public bump(discussion: Discussion): void {
    this.server = [discussion, ...this.server.filter((other) => other !== discussion)];
  }

  public ids(): string[] {
    return this.getAllItems().map((discussion) => discussion.id()!);
  }
}

describe('DiscussionListState lists a discussion once after loading more', () => {
  let state: TestState;
  let discussions: Discussion[];

  beforeEach(async () => {
    discussions = ['1', '2', '3', '4', '5', '6'].map((id) => app.store.pushObject<Discussion>(makeDiscussion({ id }))!);
    state = new TestState({});
    state.server = discussions.slice();

    await state.refresh();
  });

  test('nothing is left out when the order did not change', async () => {
    await state.loadNext();
    await state.loadNext();

    expect(state.ids()).toEqual(['1', '2', '3', '4', '5', '6']);
    expect(state.hasNext()).toBe(false);
  });

  test('a discussion realtime moved up from below the loaded pages', async () => {
    state.bump(discussions[4]);
    state.addDiscussion(discussions[4]);

    await state.loadNext();
    expect(state.ids()).toEqual(['5', '1', '2', '3']);
    expect(state.hasNext()).toBe(true);

    await state.loadNext();
    expect(state.ids()).toEqual(['5', '1', '2', '3', '4', '6']);
    expect(state.hasNext()).toBe(false);
  });

  test('a discussion that moved up without the list being told', async () => {
    state.bump(discussions[4]);

    await state.loadNext();

    expect(state.ids()).toEqual(['1', '2', '3']);
  });

  test('a page holding only listed discussions does not stop the next one', async () => {
    [discussions[4], discussions[5]].forEach((discussion) => {
      state.bump(discussion);
      state.addDiscussion(discussion);
    });

    await state.loadNext();
    expect(state.ids()).toEqual(['6', '5', '1', '2']);
    expect(state.hasNext()).toBe(true);

    await state.loadNext();
    expect(state.ids()).toEqual(['6', '5', '1', '2', '3', '4']);
  });

  test('a listed discussion the store has a fresh instance of', async () => {
    app.store.data = {};
    state.server = [discussions[4], discussions[0], app.store.pushObject<Discussion>(makeDiscussion({ id: '2' }))!, discussions[2]];

    await state.loadNext();

    expect(state.ids()).toEqual(['1', '2', '3']);
  });

  test('reloading still takes the first page as it comes', async () => {
    state.bump(discussions[4]);
    state.addDiscussion(discussions[4]);

    await state.revalidate();
    expect(state.ids()).toEqual(['5', '1']);

    await state.loadNext();
    expect(state.ids()).toEqual(['5', '1', '2', '3']);
  });
});
