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

  // Only the page's content is under test, not the page or its toolbar.
  jest.spyOn(IndexPage.prototype, 'oninit').mockImplementation(() => {});
  jest.spyOn(IndexPage.prototype, 'oncreate').mockImplementation(() => {});
  jest.spyOn(IndexPage.prototype, 'onbeforeremove').mockImplementation(() => {});
  jest.spyOn(IndexPage.prototype, 'onremove').mockImplementation(() => {});
  jest.spyOn(IndexPage.prototype, 'toolbarItems').mockImplementation(() => new ItemList());
  jest.spyOn(IndexPage.prototype, 'view').mockImplementation(function (this: IndexPage) {
    return m('div', this.contentItems().toArray());
  });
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

describe('releasing new activity on the index page', () => {
  let root: HTMLElement;
  let listTop: number;
  let scrolledTo: { element: Element; ids: string[] }[];

  const ids = () => Array.from(root.querySelectorAll<HTMLElement>('li[data-id]')).map((row) => row.dataset.id!);
  const button = () => root.querySelector<HTMLElement>('.DiscussionList-update');

  function open(releaseInterval: number) {
    app.forum.pushAttributes({ 'flarum-realtime.release-discussion-updates-interval': releaseInterval });

    m.mount(root, IndexPage);

    handlers[POSTED]({
      data: {
        type: 'posts',
        id: '31',
        attributes: { contentType: 'comment' },
        relationships: { discussion: { data: { type: 'discussions', id: '3' } } },
      },
      included: [{ type: 'discussions', id: '3', attributes: { lastPostedAt: '2026-10-06T10:10:00Z' } }],
    });
    m.redraw.sync();
  }

  beforeAll(() => {
    // As in the extension's Less: the header, and some space below it.
    const style = document.head.appendChild(document.createElement('style'));
    style.textContent = '.DiscussionList { scroll-margin-top: 68px }';
  });

  beforeEach(() => {
    jest.useFakeTimers();

    app.discussions = new DiscussionListState({});
    (app.discussions as any).pages = [{ number: 1, items: ['1', '2', '3'].map(discussion), hasPrev: false, hasNext: false }];

    root = document.body.appendChild(document.createElement('div'));
    scrolledTo = [];

    jest.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(() => ({ top: listTop }) as DOMRect);
    Element.prototype.scrollIntoView = function (this: Element) {
      scrolledTo.push({ element: this, ids: ids() });
    };
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
    jest.useRealTimers();
  });

  test('a click takes a reader further down to the top of the list, with the activity in it', () => {
    listTop = -2000;
    open(0);

    button()!.click();
    m.redraw.sync();

    expect(button()).toBeNull();
    expect(scrolledTo).toEqual([{ element: root.querySelector('.DiscussionList'), ids: ['3', '1', '2'] }]);
  });

  test('a click brings the top of the list out from behind the header', () => {
    listTop = 67;
    open(0);

    button()!.click();
    m.redraw.sync();

    expect(scrolledTo).toHaveLength(1);
  });

  test('a click leaves the page where it is while the top of the list is in view', () => {
    listTop = 68;
    open(0);

    button()!.click();
    m.redraw.sync();

    expect(ids()).toEqual(['3', '1', '2']);
    expect(scrolledTo).toEqual([]);
  });

  test('activity released by itself leaves the reader where they are', () => {
    listTop = -2000;
    open(3);

    jest.advanceTimersByTime(3000);
    m.redraw.sync();

    expect(ids()).toEqual(['3', '1', '2']);
    expect(scrolledTo).toEqual([]);
  });
});
