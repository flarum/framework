import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import mq from 'mithril-query';
import { extend } from '../../../../src/common/extend';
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

const makePost = (id: string) =>
  app.store.pushObject<Post>({
    type: 'posts',
    id,
    attributes: { number: Number(id), contentType: 'comment', contentHtml: '<p>Hi</p>', createdAt: '2026-01-01T00:00:00Z' },
    relationships: { discussion: { data: { type: 'discussions', id: '1' } } },
  })!;

async function loadedState(): Promise<TestState> {
  app.store.pushObject(makeDiscussion({ id: '1' }));

  const state = new TestState({}, 1, 2);
  state.posts = ['1', '2', '3', '4'].map(makePost);

  await state.refresh();

  return state;
}

describe('PostList is a feed of articles', () => {
  let state: TestState;

  const root = () => mq(PostList, { state }).rootEl.querySelector('.PostList')!;

  beforeEach(async () => {
    state = await loadedState();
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

describe('PostList rows', () => {
  let state: TestState;
  let output: ReturnType<typeof mq>;

  const rows = () => Array.from(output.rootEl.querySelectorAll('.PostList-discussions > li')) as HTMLElement[];
  const ids = () => rows().map((row) => row.getAttribute('data-id'));

  beforeEach(async () => {
    state = await loadedState();
    output = mq(PostList, { state });
  });

  test('keep their elements when a post is added above them', () => {
    const before = rows();

    state.insert(makePost('5'));
    output.redraw();

    expect(ids()).toEqual(['5', '1', '2']);
    expect(
      rows()
        .slice(1)
        .every((row, i) => row === before[i])
    ).toBe(true);
  });

  // Pages are requested by offset, so a new post pushes one already listed onto the next page.
  test('show a post once when the next page repeats it', async () => {
    state.posts.unshift(makePost('5'));

    await state.loadNext();
    output.redraw();
    expect(ids()).toEqual(['1', '2', '3']);

    await state.loadNext();
    output.redraw();
    expect(ids()).toEqual(['1', '2', '3', '4']);
    expect(state.getPages().map((page) => page.items.length)).toEqual([2, 2, 1]);
  });

  describe('chosen by an extension', () => {
    const original = PostList.prototype.shownPages;
    const placeholder = () => !!output.rootEl.querySelector('.Placeholder');

    afterEach(() => {
      PostList.prototype.shownPages = original;
    });

    test('are said to be missing once all are hidden, but not while there are more to load', async () => {
      extend(PostList.prototype, 'shownPages', (pages: Post[][]) => pages.forEach((page) => page.splice(0)));

      output.redraw();
      expect(placeholder()).toBe(false);

      await state.loadNext();
      output.redraw();
      expect(placeholder()).toBe(true);
    });

    test('are shown when there are no others', async () => {
      const added = makePost('9');
      extend(PostList.prototype, 'shownPages', (pages: Post[][]) => pages.unshift([added]));

      state.posts = [];
      await state.refresh();
      output.redraw();

      expect(ids()).toEqual(['9']);
    });
  });
});
