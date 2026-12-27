import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import DiscussionListState from '../../../../src/forum/states/DiscussionListState';
import Discussion from '../../../../src/common/models/Discussion';
import { makeDiscussion } from '../../../factory';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

class PinningState extends DiscussionListState {
  public pinned = new Set<string>();
  public nextPage: { ids: string[]; hasNext?: boolean } = { ids: [] };
  public failNextLoad = false;

  isPinned(discussion: Discussion): boolean {
    return this.pinned.has(discussion.id()!);
  }

  protected loadPage(): Promise<any> {
    if (this.failNextLoad) return Promise.reject(new Error('network'));

    const { ids, hasNext } = this.nextPage;

    return Promise.resolve(Object.assign(ids.map(discussion), { payload: { links: hasNext ? { next: '/' } : {}, meta: {} } }));
  }

  public ids(): string[] {
    return this.getPages()
      .flatMap((page) => page.items as Discussion[])
      .map((d) => d.id()!);
  }
}

const discussion = (id: string): Discussion =>
  app.store.getById<Discussion>('discussions', id) ?? app.store.pushObject<Discussion>(makeDiscussion({ id }))!;

describe('DiscussionListState keeps pinned discussions on top', () => {
  let state: PinningState;

  async function load(ids: string[], pinned: string[], hasNext = false): Promise<void> {
    state = new PinningState({});
    state.pinned = new Set(pinned);
    state.nextPage = { ids, hasNext };
    await state.refresh();
  }

  afterEach(() => state?.destroy());

  test('nothing is pinned in core', () => {
    const plain = new DiscussionListState({});

    expect(plain.isPinned(discussion('1'))).toBe(false);
    plain.destroy();
  });

  test('new activity goes below them, most recent first', async () => {
    await load(['1', '2', '3', '4', '5'], ['1', '2']);

    state.addDiscussion(discussion('5'));
    expect(state.ids()).toEqual(['1', '2', '5', '3', '4']);

    state.addDiscussion(discussion('9'));
    expect(state.ids()).toEqual(['1', '2', '9', '5', '3', '4']);
  });

  test('activity in a pinned one puts it above the other pinned ones', async () => {
    await load(['1', '2', '3', '4'], ['1', '2']);

    state.addDiscussion(discussion('4'));
    state.addDiscussion(discussion('2'));

    expect(state.ids()).toEqual(['2', '1', '4', '3']);
  });

  test('activity can pin a discussion, and unpin it', async () => {
    await load(['1', '2', '3'], ['1']);

    state.pinned = new Set(['1', '3']);
    state.addDiscussion(discussion('3'));
    expect(state.ids()).toEqual(['3', '1', '2']);

    state.pinned = new Set(['3']);
    state.addDiscussion(discussion('1'));
    expect(state.ids()).toEqual(['3', '1', '2']);

    state.addDiscussion(discussion('2'));
    expect(state.ids()).toEqual(['3', '2', '1']);

    state.pinned.clear();
    state.addDiscussion(discussion('1'));
    expect(state.ids()).toEqual(['1', '2', '3']);
  });

  test('a list does not move when one stops being pinned while it is open', async () => {
    await load(['1', '2', '3'], ['1']);
    state.addDiscussion(discussion('3'));

    state.pinned.clear();

    expect(state.ids()).toEqual(['1', '3', '2']);
  });

  test('what is pinned is worked out again when the list moves', async () => {
    await load(['1', '2', '3', '4'], ['1']);

    state.pinned = new Set(['3']);
    expect(state.ids()).toEqual(['1', '2', '3', '4']);

    state.addDiscussion(discussion('4'));
    expect(state.ids()).toEqual(['3', '4', '1', '2']);
  });

  test('pinned ones that fill the first page continue on the next', async () => {
    await load(['1', '2'], ['1', '2', '3'], true);
    state.addDiscussion(discussion('5'));

    state.nextPage = { ids: ['3', '4'] };
    await state.loadNext();

    expect(state.ids()).toEqual(['1', '2', '3', '5', '4']);
  });

  test('a removed one leaves the rest in order', async () => {
    await load(['1', '2', '3', '4'], ['1', '2']);
    state.addDiscussion(discussion('4'));

    state.removeDiscussion(discussion('1'));

    expect(state.ids()).toEqual(['2', '4', '3']);
  });

  test('a revalidation brings its own pinned ones', async () => {
    await load(['1', '2', '3'], ['1']);
    state.addDiscussion(discussion('9'));

    state.pinned = new Set(['2']);
    state.nextPage = { ids: ['2', '3', '1'] };
    await state.revalidate();

    expect(state.ids()).toEqual(['2', '9', '3', '1']);
  });

  test('a failed revalidation changes nothing', async () => {
    await load(['1', '2', '3'], ['1']);
    state.addDiscussion(discussion('3'));

    state.failNextLoad = true;
    await state.revalidate();

    expect(state.ids()).toEqual(['1', '3', '2']);
  });

  test('reloading forgets them', async () => {
    await load(['1', '2', '3'], ['1']);

    state.pinned.clear();
    state.nextPage = { ids: ['3', '2', '1'] };
    await state.refresh();
    state.addDiscussion(discussion('1'));

    expect(state.ids()).toEqual(['1', '3', '2']);
  });

  test('every discussion is on one page only, and loaded pages keep their own', async () => {
    await load(['1', '2', '3'], ['1']);
    const [loaded] = state.getPages();

    state.addDiscussion(discussion('3'));

    expect(state.getPages().map((page) => page.items.map((d) => d.id()))).toEqual([['1', '3'], ['2']]);
    expect(loaded.items.map((d) => d.id())).toEqual(['1', '2']);
  });

  test('moveToTop leaves other lists alone, which addDiscussion does not', async () => {
    await load(['1', '2', '3'], ['1']);
    const other = new PinningState({});
    other.nextPage = { ids: ['3', '2'] };
    await other.refresh();

    state.moveToTop(discussion('3'));
    expect(state.ids()).toEqual(['1', '3', '2']);
    expect(other.ids()).toEqual(['3', '2']);

    state.addDiscussion(discussion('3'));
    expect(other.ids()).toEqual(['2']);
    other.destroy();
  });

  test('isAtTop tells whether adding a discussion would move it', async () => {
    await load(['1', '2', '3', '4'], ['1', '2']);

    expect(['1', '2', '3', '4'].filter((id) => state.isAtTop(discussion(id)))).toEqual(['1', '3']);

    // Pinned since: it would go above the others.
    state.pinned.add('3');
    expect(state.isAtTop(discussion('3'))).toBe(false);

    // One further down pinned since: it would go above.
    state.pinned = new Set(['1', '2', '4']);
    expect(state.isAtTop(discussion('3'))).toBe(false);

    // Unpinned since: the ones below would go above them.
    state.pinned.clear();
    expect(state.isAtTop(discussion('3'))).toBe(false);
  });
});
