import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import m from 'mithril';
import mq from 'mithril-query';
import { jest } from '@jest/globals';
import ReplyPlaceholder from '../../../../src/forum/components/ReplyPlaceholder';
import app from '../../../../src/forum/app';

beforeAll(() => {
  bootstrapForum();
  app.boot();

  app.store.pushPayload({ data: { type: 'users', id: '1', attributes: { username: 'alice', displayName: 'alice' } } });
  app.session.user = app.store.getById('users', '1')!;
});

describe('ReplyPlaceholder', () => {
  const composing = { discussion: {} as any, composingReply: () => true };

  // The discussion page has an <h1> title, so the author being composed is an <h2> to keep the heading order valid.
  test('the author name is a second level heading while composing', () => {
    expect(mq(ReplyPlaceholder, composing)).toHaveElement('h2.PostUser-name');
  });

  test('the author name follows the requested level while composing', () => {
    const out = mq(ReplyPlaceholder, { ...composing, headingLevel: 3 });

    expect(out).toHaveElement('h3.PostUser-name');
    expect(out).not.toHaveElement('h2.PostUser-name');
  });

  test('has no heading while it is only a placeholder', () => {
    expect(mq(ReplyPlaceholder, { discussion: {} as any, composingReply: () => false })).not.toHaveElement('.PostUser-name');
  });
});

describe('the room the preview takes', () => {
  let composing: boolean;
  let root: HTMLElement;

  const preview = () => root.querySelector<HTMLElement>('.editing')!;

  const setComposing = (value: boolean) => {
    composing = value;
    m.redraw.sync();
  };

  beforeEach(() => {
    // jsdom has no layout.
    jest.spyOn($.fn as any, 'outerHeight').mockImplementation(function (this: any, margins: any) {
      return this[0].isConnected && this[0].matches('.ReplyPlaceholder') && margins ? 117 : 0;
    });

    composing = false;
    root = document.body.appendChild(document.createElement('div'));
    m.mount(root, { view: () => m(ReplyPlaceholder as any, { discussion: {}, composingReply: () => composing }) });
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
    jest.restoreAllMocks();
  });

  // Otherwise iOS can draw the composer partly off the screen.
  test('is at least what the placeholder took, behind a composer that covers it', () => {
    jest.spyOn(app.composer, 'locksPage').mockReturnValue(true);

    setComposing(true);
    expect(preview().style.minHeight).toBe('117px');

    // The placeholder is gone by now.
    m.redraw.sync();
    expect(preview().style.minHeight).toBe('117px');
  });

  test('is only what it needs beside a docked composer', () => {
    const locksPage = jest.spyOn(app.composer, 'locksPage').mockReturnValue(true);
    setComposing(true);
    setComposing(false);

    locksPage.mockReturnValue(false);
    setComposing(true);

    expect(preview().style.minHeight).toBe('');
  });
});

describe('the page behind the composer, as the preview grows', () => {
  const placeholder = Object.create(ReplyPlaceholder.prototype) as ReplyPlaceholder;
  let scrollTop: number;
  let documentHeight: number;
  let visibleHeight: number;

  beforeEach(() => {
    documentHeight = 2000;
    visibleHeight = 600;

    // jsdom has no layout.
    jest.spyOn($.fn as any, 'height').mockImplementation(function (this: any) {
      return this[0] === window ? 600 : documentHeight;
    });
    jest.spyOn($.fn as any, 'scrollTop').mockImplementation(function (this: any, value?: number) {
      if (value === undefined) return scrollTop;
      scrollTop = Math.min(value, documentHeight - visibleHeight);
      return this;
    });
  });

  afterEach(() => jest.restoreAllMocks());

  const grow = jest.fn(() => {
    documentHeight += 40;
  });

  test('stays at its bottom', () => {
    jest.spyOn(app.composer, 'locksPage').mockReturnValue(false);
    scrollTop = 1400;

    placeholder.anchorPreview(grow);

    expect(scrollTop).toBe(1440);
  });

  // iOS lets the page scroll further with its soft keyboard up, which is what keeps a docked composer above it.
  test('stays at its bottom with a soft keyboard up', () => {
    jest.spyOn(app.composer, 'locksPage').mockReturnValue(false);
    visibleHeight = 300;
    scrollTop = 1700;

    placeholder.anchorPreview(grow);

    expect(scrollTop).toBe(1740);
  });

  test('stays where it is when it was not at the bottom', () => {
    jest.spyOn(app.composer, 'locksPage').mockReturnValue(false);
    scrollTop = 900;

    placeholder.anchorPreview(grow);

    expect(scrollTop).toBe(900);
  });

  test('stays where it is while the composer locks it', () => {
    jest.spyOn(app.composer, 'locksPage').mockReturnValue(true);
    scrollTop = 1400;
    grow.mockClear();

    placeholder.anchorPreview(grow);

    expect(grow).toHaveBeenCalledTimes(1);
    expect(scrollTop).toBe(1400);
  });
});
