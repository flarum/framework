import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import ItemList from 'flarum/common/utils/ItemList';
import IndexPage from 'flarum/forum/components/IndexPage';
import DiscussionListState from 'flarum/forum/states/DiscussionListState';
import type Discussion from 'flarum/common/models/Discussion';

import addNewActivity from '../../../../../src/forum/extend/DiscussionList/NewActivity';
import RealtimeState from '../../../../../src/forum/RealtimeState';

const POSTED = 'Flarum\\Post\\Event\\Posted';

const handlers: Record<string, (data: unknown) => void> = {};

beforeAll(() => {
  bootstrapForum();
  app.boot();

  // 0: released when the reader clicks the button.
  app.forum.pushAttributes({ 'flarum-realtime.release-discussion-updates-interval': 0 });

  // Only the page's content is under test, not the page or its toolbar.
  jest.spyOn(IndexPage.prototype, 'oninit').mockImplementation(() => {});
  jest.spyOn(IndexPage.prototype, 'toolbarItems').mockImplementation(() => new ItemList());
  addNewActivity();

  RealtimeState.notifyPublicChannelReady({
    bind: (event: string, handler: (data: unknown) => void) => (handlers[event] = handler),
    unbind: () => {},
  } as any);
});

const discussion = (id: string): Discussion =>
  app.store.pushPayload<Discussion>({
    data: { type: 'discussions', id, attributes: { title: `Discussion ${id}`, commentCount: 1, lastPostedAt: '2026-10-06T10:00:00Z' } },
  });

describe('new activity on the index page', () => {
  let root: HTMLElement;
  let page: IndexPage;

  const render = () => m.render(root, page.contentItems().toArray());
  const rows = () => Array.from(root.querySelectorAll<HTMLElement>('li[data-id]'));
  const ids = () => rows().map((row) => row.dataset.id);
  const button = () => root.querySelector<HTMLElement>('.DiscussionList-update');

  beforeEach(() => {
    app.discussions = new DiscussionListState({});
    (app.discussions as any).pages = [{ number: 1, items: ['1', '2', '3'].map(discussion), hasPrev: false, hasNext: false }];

    root = document.body.appendChild(document.createElement('div'));
    page = Object.create(IndexPage.prototype);
    page.element = root;
    page.oninit({} as any);
    render();
  });

  afterEach(() => {
    m.render(root, null);
    root.remove();
  });

  test('the button comes and goes without the rows being rebuilt', () => {
    const [first, second] = rows();
    const link = second.querySelector('a')!;
    link.focus();

    handlers[POSTED]({
      data: {
        type: 'posts',
        id: '31',
        attributes: { contentType: 'comment' },
        relationships: { discussion: { data: { type: 'discussions', id: '3' } } },
      },
      included: [{ type: 'discussions', id: '3', attributes: { lastPostedAt: '2026-10-06T10:10:00Z' } }],
    });
    render();

    expect(button()).not.toBeNull();
    expect(rows()[0]).toBe(first);
    expect(rows()[1]).toBe(second);
    expect(document.activeElement).toBe(link);

    button()!.click();
    render();

    expect(button()).toBeNull();
    expect(ids()).toEqual(['3', '1', '2']);
    expect(rows()[1]).toBe(first);
    expect(rows()[2]).toBe(second);
    expect(document.activeElement).toBe(link);
  });
});
