import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import mq from 'mithril-query';
import { extend } from '../../../../src/common/extend';
import DiscussionList from '../../../../src/forum/components/DiscussionList';
import DiscussionListItem from '../../../../src/forum/components/DiscussionListItem';
import DiscussionListState from '../../../../src/forum/states/DiscussionListState';
import type Discussion from '../../../../src/common/models/Discussion';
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
    const links = this.server.length > start + 2 ? { next: 'next' } : {};

    return Promise.resolve(Object.assign(this.server.slice(start, start + 2), { payload: { links, meta: {} } }));
  }

  /** Someone posts in the discussion: the server now lists it first. */
  public bump(discussion: Discussion): void {
    this.server = [discussion, ...this.server.filter((other) => other !== discussion)];
  }
}

describe('DiscussionList shows a discussion once', () => {
  let state: TestState;
  let discussions: Discussion[];

  const rows = () => Array.from(mq(DiscussionList, { state }).rootEl.querySelectorAll('.DiscussionList-discussions > li')) as HTMLElement[];
  const ids = () => rows().map((row) => row.getAttribute('data-id'));
  const positions = () => rows().map((row) => row.querySelector('[role=article]')?.getAttribute('aria-posinset'));

  beforeEach(async () => {
    discussions = ['1', '2', '3', '4', '5', '6'].map((id) => app.store.pushObject<Discussion>(makeDiscussion({ id }))!);
    state = new TestState({});
    state.server = discussions.slice();

    await state.refresh();
  });

  test('all of them when the order did not change', async () => {
    await state.loadNext();
    await state.loadNext();

    expect(ids()).toEqual(['1', '2', '3', '4', '5', '6']);
    expect(positions()).toEqual(['1', '2', '3', '4', '5', '6']);
  });

  test('after realtime moved one up from below the loaded pages', async () => {
    state.bump(discussions[4]);
    state.addDiscussion(discussions[4]);

    await state.loadNext();
    expect(ids()).toEqual(['5', '1', '2', '3']);

    await state.loadNext();
    expect(ids()).toEqual(['5', '1', '2', '3', '4', '6']);
    expect(positions()).toEqual(['1', '2', '3', '4', '5', '6']);
  });

  test('after one moved up without the list being told', async () => {
    state.bump(discussions[4]);

    await state.loadNext();

    expect(ids()).toEqual(['1', '2', '3']);
    expect(positions()).toEqual(['1', '2', '3']);
  });

  test('when a whole page repeats the one before it', async () => {
    state.bump(discussions[5]);
    state.bump(discussions[4]);

    await state.loadNext();
    expect(ids()).toEqual(['1', '2']);

    await state.loadNext();
    expect(ids()).toEqual(['1', '2', '3', '4']);
  });

  test('when the store has a fresh instance of it', async () => {
    app.store.data = {};
    state.server = [discussions[4], discussions[0], app.store.pushObject<Discussion>(makeDiscussion({ id: '2' }))!, discussions[2]];

    await state.loadNext();

    expect(ids()).toEqual(['1', '2', '3']);
  });

  test('and not at all once it is deleted', async () => {
    state.bump(discussions[4]);
    await state.loadNext();

    state.removeDiscussion(discussions[1]);

    expect(ids()).toEqual(['1', '3']);
  });

  // A list that works out its next offset from what its pages hold (Deck)
  // would otherwise ask for the same page again.
  test('while its pages keep what the server sent', async () => {
    state.bump(discussions[4]);

    await state.loadNext();

    expect(ids()).toEqual(['1', '2', '3']);
    expect(state.getPages().map((page) => page.items.length)).toEqual([2, 2]);
  });

  test('and lets an extension change which ones', async () => {
    const original = DiscussionList.prototype.shownPages;

    try {
      // Hide one, and move the last one of the second page to the top.
      extend(DiscussionList.prototype, 'shownPages', (pages: Discussion[][]) => {
        pages[0].splice(0, 1);
        pages[0].unshift(pages[1].pop()!);
      });

      await state.loadNext();

      expect(ids()).toEqual(['4', '2', '3']);
      expect(positions()).toEqual(['1', '2', '3']);
      expect(state.getPages().map((page) => page.items.map((discussion) => discussion.id()))).toEqual([
        ['1', '2'],
        ['3', '4'],
      ]);
    } finally {
      DiscussionList.prototype.shownPages = original;
    }
  });
});

describe('DiscussionList says it is empty', () => {
  const original = DiscussionList.prototype.shownPages;
  let state: TestState;

  const list = () => {
    const root = mq(DiscussionList, { state }).rootEl;

    return {
      rows: root.querySelectorAll('.DiscussionList-discussions > li').length,
      placeholder: !!root.querySelector('.Placeholder'),
      loadMore: !!root.querySelector('.DiscussionList-loadMore .Button'),
    };
  };

  const load = (ids: string[]) => {
    state = new TestState({});
    state.server = ids.map((id) => app.store.pushObject<Discussion>(makeDiscussion({ id }))!);

    return state.refresh();
  };

  const hideAll = () => extend(DiscussionList.prototype, 'shownPages', (pages: Discussion[][]) => pages.forEach((page) => page.splice(0)));

  afterEach(() => {
    DiscussionList.prototype.shownPages = original;
  });

  test('when there are no discussions', async () => {
    await load([]);

    expect(list()).toEqual({ rows: 0, placeholder: true, loadMore: false });
  });

  test('but not before it has loaded', async () => {
    const loaded = load([]);

    expect(list()).toEqual({ rows: 0, placeholder: false, loadMore: false });

    await loaded;
  });

  test('when an extension hides all of them', async () => {
    await load(['1', '2']);
    hideAll();

    expect(list()).toEqual({ rows: 0, placeholder: true, loadMore: false });
  });

  test('but not while there are more to load', async () => {
    await load(['1', '2', '3']);
    hideAll();

    expect(list()).toEqual({ rows: 0, placeholder: false, loadMore: true });

    await state.loadNext();

    expect(list()).toEqual({ rows: 0, placeholder: true, loadMore: false });
  });

  // Deck empties a column this way before it loads the next discussions.
  test('when all of them are taken out, even with more to load', async () => {
    await load(['1', '2', '3']);
    state.getPages()[0].items.splice(0);

    expect(state.hasNext()).toBe(true);
    expect(list()).toEqual({ rows: 0, placeholder: true, loadMore: false });
  });

  test('but not when an extension adds one', async () => {
    await load([]);

    const added = app.store.pushObject<Discussion>(makeDiscussion({ id: '9' }))!;
    extend(DiscussionList.prototype, 'shownPages', (pages: Discussion[][]) => pages.unshift([added]));

    expect(list()).toEqual({ rows: 1, placeholder: false, loadMore: false });
  });
});

describe('DiscussionList is a feed of articles', () => {
  let state: TestState;
  let discussions: Discussion[];

  const list = () => mq(DiscussionList, { state }).rootEl.querySelector('.DiscussionList')!;

  beforeEach(async () => {
    discussions = ['1', '2', '3'].map((id) => app.store.pushObject<Discussion>(makeDiscussion({ id }))!);
    state = new TestState({});
    state.server = discussions.slice();

    await state.refresh();
  });

  test('with no role on the list elements that ARIA in HTML does not allow there', () => {
    const root = list();

    expect(root.matches('.DiscussionList[role=feed]')).toBe(true);
    expect(root.querySelector('.DiscussionList-discussions')!.matches('ul[role=none]')).toBe(true);

    const rows = Array.from(root.querySelectorAll('.DiscussionList-discussions > li'));

    expect(rows).toHaveLength(2);
    rows.forEach((row, i) => {
      expect(row.getAttribute('role')).toBe('none');
      expect(row.firstElementChild!.matches(`.DiscussionListItem[role=article][aria-setsize="-1"][aria-posinset="${i + 1}"]`)).toBe(true);
    });
  });

  test('whose "Load more" is an article while there is one', async () => {
    expect(list().querySelector('.DiscussionList-loadMore')!.getAttribute('role')).toBe('article');

    await state.loadNext();

    expect(list().querySelector('.DiscussionList-loadMore')!.hasAttribute('role')).toBe(false);
  });

  test('that says when it is busy', async () => {
    expect(list().getAttribute('aria-busy')).toBe('false');

    const loading = state.loadNext();
    expect(list().getAttribute('aria-busy')).toBe('true');

    await loading;
    expect(list().getAttribute('aria-busy')).toBe('false');
  });

  // The items only redraw for what their SubtreeRetainer checks.
  test('that are renumbered when one moves up', () => {
    const output = mq(DiscussionList, { state });
    const numbered = () =>
      Array.from(output.rootEl.querySelectorAll('.DiscussionList-discussions > li')).map((row) => [
        row.getAttribute('data-id'),
        row.querySelector('[role=article]')?.getAttribute('aria-posinset'),
      ]);

    state.addDiscussion(discussions[1]);
    output.redraw();

    expect(numbered()).toEqual([
      ['2', '1'],
      ['1', '2'],
    ]);
  });
});

// Recreating them would lose the reader's scroll position, focus and open menus.
describe('DiscussionList keeps the elements of its rows', () => {
  let state: TestState;
  let discussions: Discussion[];

  beforeEach(async () => {
    discussions = ['1', '2', '3', '4', '5'].map((id) => app.store.pushObject<Discussion>(makeDiscussion({ id }))!);
    state = new TestState({});
    state.server = discussions.slice();

    await state.refresh();
    await state.loadNext();
  });

  test.each([
    ['one moves to the top', () => state.addDiscussion(discussions[3]), ['4', '1', '2', '3']],
    ['a new one arrives', () => state.addDiscussion(discussions[4]), ['5', '1', '2', '3', '4']],
    ['the list is loaded again', () => state.revalidate(), ['1', '2']],
  ])('when %s', async (_, change, order) => {
    const output = mq(DiscussionList, { state });
    const rows = () =>
      new Map(Array.from(output.rootEl.querySelectorAll('.DiscussionList-discussions > li')).map((row) => [row.getAttribute('data-id'), row]));
    const before = rows();

    await change();
    output.redraw();

    const after = rows();

    expect([...after.keys()]).toEqual(order);
    after.forEach((row, id) => before.has(id) && expect(row === before.get(id)).toBe(true));
  });
});

describe('DiscussionListItem outside a feed', () => {
  test('is not an article', () => {
    const discussion = app.store.pushObject<Discussion>(makeDiscussion({ id: '1' }))!;
    const item = mq(DiscussionListItem, { discussion, params: {} }).rootEl.querySelector('.DiscussionListItem')!;

    ['role', 'aria-setsize', 'aria-posinset'].forEach((attr) => expect(item.hasAttribute(attr)).toBe(false));
  });
});
