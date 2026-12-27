import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import mq from 'mithril-query';
import PostList from '../../../../src/forum/components/PostList';
import PostListState from '../../../../src/forum/states/PostListState';
import type { ApiResponsePlural } from '../../../../src/common/Store';
import type { SavedModelData } from '../../../../src/common/Model';
import type Post from '../../../../src/common/models/Post';
import { makeDiscussion } from '../../../factory';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

beforeEach(() => {
  app.store.data = {};
});

class TestState extends PostListState {
  public posts: Post[] = [];

  protected loadPage(page: number = 1): Promise<ApiResponsePlural<Post>> {
    const start = (page - 1) * 2;
    const items = this.posts.slice(start, start + 2);
    const links = { first: 'first', ...(this.posts.length > start + 2 && { next: 'next' }) };

    return Promise.resolve(Object.assign(items, { payload: { data: items.map((post) => post.data as SavedModelData), links } }));
  }

  /** Someone posts: Deck's columns list it above the pages already loaded. */
  public insert(post: Post): void {
    this.extraPosts.unshift(post);
  }
}

describe('PostList is a feed of articles', () => {
  let state: TestState;

  const root = () => mq(PostList, { state }).rootEl.querySelector('.PostList')!;

  beforeEach(async () => {
    app.store.pushObject(makeDiscussion({ id: '1' }));

    state = new TestState({}, 1, 2);
    state.posts = ['1', '2', '3', '4'].map((id) =>
      app.store.pushObject<Post>({
        type: 'posts',
        id,
        attributes: { number: Number(id), contentType: 'comment', contentHtml: '<p>Hi</p>', createdAt: '2026-01-01T00:00:00Z' },
        relationships: { discussion: { data: { type: 'discussions', id: '1' } } },
      })!
    );

    await state.refresh();
  });

  test('with no role on the list elements that ARIA in HTML does not allow there', async () => {
    await state.loadNext();

    expect(root().matches('.PostList[role=feed]')).toBe(true);
    expect(root().querySelector('.PostList-discussions')!.matches('ul[role=none]')).toBe(true);

    const rows = Array.from(root().querySelectorAll('.PostList-discussions > li'));

    expect(rows).toHaveLength(4);
    rows.forEach((row, i) => {
      expect(row.getAttribute('role')).toBe('none');
      expect(row.firstElementChild!.matches(`.PostListItem[role=article][aria-setsize="-1"][aria-posinset="${i + 1}"]`)).toBe(true);
    });
  });

  test('numbered in order when a page is not full', async () => {
    state.insert(state.posts.pop()!);
    await state.loadNext();

    const positions = Array.from(root().querySelectorAll('.PostListItem')).map((item) => item.getAttribute('aria-posinset'));

    expect(positions).toEqual(['1', '2', '3', '4']);
  });

  test('whose "Load more" is an article while there is one', async () => {
    expect(root().querySelector('.PostList-loadMore')!.getAttribute('role')).toBe('article');

    await state.loadNext();

    expect(root().querySelector('.PostList-loadMore')!.hasAttribute('role')).toBe(false);
  });

  test('that says when it is busy', async () => {
    expect(root().getAttribute('aria-busy')).toBe('false');

    const loading = state.loadNext();
    expect(root().getAttribute('aria-busy')).toBe('true');

    await loading;
  });
});
