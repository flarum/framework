import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import Model from 'flarum/common/Model';
import type Discussion from 'flarum/common/models/Discussion';
import User from 'flarum/common/models/User';
import { extend } from 'flarum/common/extend';
import DiscussionListState from 'flarum/forum/states/DiscussionListState';
import keepStickyOnTop from '../../../src/forum/keepStickyOnTop';

beforeAll(() => {
  bootstrapForum();
  app.boot();
  app.store.models.tags = class extends Model {};

  // What flarum/tags and flarum/subscriptions do to the list's request.
  extend(DiscussionListState.prototype, 'requestParams', function (this: DiscussionListState, params) {
    const filter = params.filter as Record<string, unknown>;
    if (this.getParams().tags) filter.tag = this.getParams().tags;
    if (this.getParams().onFollowing) filter.subscription = 'following';
  });

  keepStickyOnTop();
});

const NOBODY = { pinStickyOnAllDiscussions: false, onlyStickyUnreadDiscussions: false };
const UNREAD = { pinStickyOnAllDiscussions: true, onlyStickyUnreadDiscussions: true };
const ALWAYS = { pinStickyOnAllDiscussions: true, onlyStickyUnreadDiscussions: false };

describe('keepStickyOnTop', () => {
  let list: DiscussionListState;

  function settings(attributes: Record<string, boolean>): void {
    app.store.pushPayload({ data: { type: 'forums', id: '1', attributes: { ...attributes } } } as any);
    app.forum = app.store.getById('forums', '1')!;
  }

  function actor(attributes: Record<string, unknown> | null): void {
    app.session.user = attributes && new User({ type: 'users', id: '1', attributes } as any, app.store);
  }

  function discussion(id: string, attributes: Record<string, unknown> = {}): Discussion {
    return app.store.pushPayload({
      data: {
        type: 'discussions',
        id,
        attributes: { title: id, lastPostedAt: '2026-10-01T10:00:00Z', commentCount: 3, lastPostNumber: 3, isSticky: false, ...attributes },
      },
    } as any) as any;
  }

  async function orderAfterReply(params: Record<string, unknown>, sticky: Record<string, unknown> = {}): Promise<string[]> {
    list = new DiscussionListState(params as any);
    const results = [discussion('1', { isSticky: true, ...sticky }), discussion('2'), discussion('3')];
    (list as any).loadPage = () => Promise.resolve(Object.assign(results, { payload: {} }));

    await list.refresh();
    list.addDiscussion(discussion('3', { lastPostedAt: '2026-10-02T10:00:00Z', lastPostNumber: 4 }));

    return list.getPages().flatMap((page) => page.items.map((d) => d.id()!));
  }

  const BELOW = ['1', '3', '2'];
  const ABOVE = ['3', '1', '2'];

  beforeEach(() => {
    app.store.data = {};
    settings(UNREAD);
    actor({});
    app.store.pushPayload({
      data: [
        { type: 'tags', id: '1', attributes: { slug: 'general', defaultSort: null } },
        { type: 'tags', id: '2', attributes: { slug: 'active', defaultSort: 'latest' } },
        { type: 'tags', id: '3', attributes: { slug: 'fresh', defaultSort: 'newest' } },
      ],
    } as any);
  });

  afterEach(() => list?.destroy());

  test.each([
    ['only unread', UNREAD, BELOW],
    ['always', ALWAYS, BELOW],
    ['never', NOBODY, ABOVE],
  ])('All Discussions, pinning %s: an unread sticky', async (_, forum, expected) => {
    settings(forum);

    expect(await orderAfterReply({})).toEqual(expected);
  });

  test.each([
    ['only unread', UNREAD, ABOVE],
    ['always', ALWAYS, BELOW],
    ['never', NOBODY, ABOVE],
  ])('All Discussions, pinning %s: a sticky already read', async (_, forum, expected) => {
    settings(forum);

    expect(await orderAfterReply({}, { lastReadPostNumber: 3 })).toEqual(expected);
  });

  test('All Discussions: a sticky from before everything was marked read', async () => {
    actor({ markedAllAsReadAt: '2026-10-01T12:00:00Z' });

    expect(await orderAfterReply({})).toEqual(ABOVE);
  });

  test('All Discussions: to a guest every sticky is unread', async () => {
    actor(null);

    expect(await orderAfterReply({})).toEqual(BELOW);
  });

  test('a tag pins them whatever the settings, and read or not', async () => {
    settings(NOBODY);

    expect(await orderAfterReply({ tags: 'general' }, { lastReadPostNumber: 3 })).toEqual(BELOW);
  });

  test('every tag but one', async () => {
    expect(await orderAfterReply({ filter: { '-tag': 'general' } })).toEqual(BELOW);
    expect(await orderAfterReply({ filter: { '-tag': 'active' }, sort: 'latest' })).toEqual(ABOVE);
  });

  test('All Discussions: an unread sticky with no visible comments', async () => {
    expect(await orderAfterReply({}, { commentCount: 0 })).toEqual(BELOW);
  });

  test('a tag that opens in a sort of its own', async () => {
    expect(await orderAfterReply({ tags: 'Active', sort: 'latest' })).toEqual(BELOW);
  });

  test.each([
    ['a sort chosen on All Discussions', { sort: 'latest' }],
    ['a sort chosen on a tag', { tags: 'general', sort: 'latest' }],
    ['a sort that is not the one the tag opens in', { tags: 'fresh', sort: 'latest' }],
    ['a tag that is not loaded, with a sort', { tags: 'unknown', sort: 'latest' }],
    ['Following', { onFollowing: true }],
    ['a tag within Following', { tags: 'general', onFollowing: true }],
    ['a filtered list', { filter: { author: 'admin' } }],
    ['a search', { q: 'words' }],
  ])('pins nothing in %s', async (_, params) => {
    settings(ALWAYS);

    expect(await orderAfterReply(params)).toEqual(ABOVE);
  });

  test('a reply to a sticky already read pins it again', async () => {
    await orderAfterReply({}, { lastReadPostNumber: 3 });

    list.addDiscussion(discussion('1', { isSticky: true, lastPostNumber: 4, lastPostedAt: '2026-10-03T10:00:00Z' }));
    list.addDiscussion(discussion('2', { lastPostNumber: 4, lastPostedAt: '2026-10-04T10:00:00Z' }));

    expect(list.getPages().flatMap((page) => page.items.map((d) => d.id()!))).toEqual(['1', '2', '3']);
  });

  test('stickying and unstickying while the list is open', async () => {
    const ids = () => list.getPages().flatMap((page) => page.items.map((d) => d.id()!));

    await orderAfterReply({ tags: 'general' });
    discussion('1', { isSticky: false });
    discussion('2', { isSticky: true });
    expect(ids()).toEqual(['1', '3', '2']);

    list.addDiscussion(discussion('4', { lastPostedAt: '2026-10-03T10:00:00Z' }));
    expect(ids()).toEqual(['2', '4', '3', '1']);
  });

  test('reading a pinned one does not move the list', async () => {
    expect(await orderAfterReply({})).toEqual(BELOW);

    discussion('1', { isSticky: true, lastReadPostNumber: 3 });

    expect(list.getPages().flatMap((page) => page.items.map((d) => d.id()!))).toEqual(BELOW);
  });
});
