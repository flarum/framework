import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import Button from 'flarum/common/components/Button';
import Post from 'flarum/common/models/Post';
import CommentPost from 'flarum/forum/components/CommentPost';
import PostControls from 'flarum/forum/utils/PostControls';
import { extend } from 'flarum/common/extend';
import extractText from 'flarum/common/utils/extractText';
import { jest } from '@jest/globals';
import mq from 'mithril-query';
import 'ext:flarum/approval/forum/index';
import flagsExtenders from '../../../src/forum/extend';
import addFlagsToPosts from '../../../src/forum/addFlagsToPosts';

const HIDE = 'core.forum.post_controls.delete_button';
const RESTORE = 'core.forum.post_controls.restore_button';
const DELETE_FOREVER = 'core.forum.post_controls.delete_forever_button';
const APPROVE = 'flarum-approval.forum.post_controls.approve_button';
const CUSTOM = 'custom';

/** The handler behind the button another extension adds to the bar. */
let customAction: () => unknown;
let request: any;
let answer: (confirmed: boolean) => void;
let lastId = 0;

/** What the API answers: the saved post for an update, nothing for a deletion. */
const respond = async ({ method, body }: any) => (method === 'PATCH' ? { data: body.data } : undefined);

beforeAll(() => {
  bootstrapForum();
  addFlagsToPosts();
  app.boot();

  // A missing translation is a bare string, which the post's header can't render.
  app.translator.addTranslations({ 'flarum-approval.forum.post.awaiting_approval_text': 'Awaiting approval' });
  app.bootExtensions({ 'flarum-flags': { extend: flagsExtenders } } as any);
  (app as any).flags = { clear: jest.fn() };

  extend(PostControls as any, 'destructiveControls', (items: any, post: Post) => {
    if (post.attribute('hasCustomAction')) items.add('custom', m(Button, { onclick: () => customAction() }, CUSTOM));
  });
});

beforeEach(() => {
  request = jest.spyOn(app, 'request').mockImplementation(respond as any);
  jest.spyOn(app, 'confirm').mockImplementation(() => new Promise((resolve) => (answer = resolve)));
});

afterEach(() => jest.restoreAllMocks());

function flaggedPost(attributes: Record<string, unknown> = {}, flagType = 'user'): Post {
  const id = String(++lastId);

  app.store.pushPayload({
    data: {
      type: 'posts',
      id,
      attributes: { number: 2, contentType: 'comment', isApproved: true, canHide: true, canDelete: true, canApprove: true, ...attributes },
      relationships: {
        discussion: { data: { type: 'discussions', id: '1' } },
        flags: { data: [{ type: 'flags', id }] },
      },
    },
    included: [
      { type: 'flags', id, attributes: { type: flagType, reason: 'spam' } },
      { type: 'discussions', id: '1', attributes: { title: 'Discussion' }, relationships: { posts: { data: [{ type: 'posts', id: '9999' }] } } },
    ],
  } as any);

  return app.store.getById<Post>('posts', id)!;
}

function show(post: Post) {
  const page = mq({ view: () => m(CommentPost as any, { post }) });
  // The first redraw always rebuilds a post; later ones only when something it checks has changed.
  page.redraw();

  return page;
}

function press(page: any, label: string): void {
  const text = extractText(app.translator.trans(label));
  const button = Array.from(page.find('.Post-flagged-actions button')).find((el: any) => el.textContent.trim() === text) as HTMLElement;

  expect(button).toBeDefined();
  button.click();
}

const settle = () => new Promise((resolve) => setTimeout(resolve));
const sent = () => request.mock.calls.map(([options]: any) => `${options.method} ${options.url.replace(/^.*\/posts\/\d+/, '')}`);
const isFlagged = (post: Post) => !!(post as any).flags()?.length;
const fail = () => request.mockImplementation(({ url }: any) => (url.endsWith('/flags') ? Promise.resolve() : Promise.reject(new Error('500'))));

/**
 * Collects what the flag bar leaves unhandled when an action rejects, which the browser reports and
 * Jest would fail the test for.
 */
function collectUnhandled(action: 'hideAction' | 'restoreAction' | 'approveAction'): unknown[] {
  const unhandled: unknown[] = [];
  const original = (PostControls as any)[action];

  jest.spyOn(PostControls as any, action).mockImplementation(function (this: Post) {
    const result: Promise<unknown> = original.call(this);
    const then = result.then.bind(result);

    result.then = ((...handlers: any[]) => {
      const derived = then(...handlers);
      derived.catch((error) => unhandled.push(error));

      return derived;
    }) as any;

    return result;
  });

  return unhandled;
}

describe.each([
  ['hide', HIDE, {}, 'PATCH '],
  ['delete forever', DELETE_FOREVER, { hiddenAt: '2026-10-01T10:00:00+00:00' }, 'DELETE '],
])('the %s button', (_, label, attributes, actionRequest) => {
  it('keeps the flags while the confirmation is open', async () => {
    const post = flaggedPost(attributes);
    press(show(post), label);
    await settle();

    expect(sent()).toEqual([]);
    expect(isFlagged(post)).toBe(true);
  });

  it('keeps the flags when the confirmation is cancelled', async () => {
    const post = flaggedPost(attributes);
    press(show(post), label);
    answer(false);
    await settle();

    expect(sent()).toEqual([]);
    expect(isFlagged(post)).toBe(true);
  });

  it('keeps the flags when the confirmed request fails', async () => {
    fail();
    if (label === HIDE) collectUnhandled('hideAction');

    const post = flaggedPost(attributes);
    const page = show(post);
    press(page, label);
    answer(true);
    await settle();
    page.redraw();

    expect(sent()).toEqual([actionRequest]);
    expect(isFlagged(post)).toBe(true);
    // To try again: a failed hide mustn't leave it offering to restore the post.
    press(page, label);
  });
});

it('dismisses the flags once a confirmed hide has succeeded', async () => {
  let finish: () => void;
  request.mockImplementationOnce((options: any) => new Promise((resolve) => (finish = () => resolve(respond(options)))));

  const post = flaggedPost();
  const page = show(post);
  press(page, HIDE);
  answer(true);
  await settle();
  page.redraw();

  expect(sent()).toEqual(['PATCH ']);
  expect(page.has('.Post-flagged')).toBe(true);

  finish!();
  await settle();
  page.redraw();

  expect(sent()).toEqual(['PATCH ', 'DELETE /flags']);
  expect(page.has('.Post-flagged')).toBe(false);
  // Collapsed, like any hidden post: the bar had revealed it while the request was running.
  expect(page.has('.Post--hidden')).toBe(true);
  expect(page.has('.revealContent')).toBe(false);
});

// The server deletes them with the post, and answers 404 when asked to dismiss them after that.
it('only forgets the flags locally once the post itself is deleted', async () => {
  const post = flaggedPost({ hiddenAt: '2026-10-01T10:00:00+00:00' });
  const page = show(post);
  press(page, DELETE_FOREVER);
  answer(true);
  await settle();
  page.redraw();

  expect(sent()).toEqual(['DELETE ']);
  // A list of posts can still be showing it.
  expect(page.has('.Post-flagged')).toBe(false);
});

describe.each([
  ['restore', RESTORE, 'restoreAction', { hiddenAt: '2026-10-01T10:00:00+00:00' }],
  ['approve', APPROVE, 'approveAction', { isApproved: false }],
] as const)('the %s button', (_, label, action, attributes) => {
  it('dismisses the flags once it has succeeded', async () => {
    const post = flaggedPost(attributes);
    press(show(post), label);
    await settle();

    expect(sent()).toEqual(['PATCH ', 'DELETE /flags']);
    expect(isFlagged(post)).toBe(false);
  });

  it('keeps the flags when it fails', async () => {
    fail();
    const unhandled = collectUnhandled(action);

    const post = flaggedPost(attributes);
    press(show(post), label);
    await settle();

    expect(sent()).toEqual(['PATCH ']);
    expect(isFlagged(post)).toBe(true);
    expect(unhandled).toHaveLength(1);
  });
});

// The server removed it with the approval, and dismissing would take any report made since.
it('sends no dismissal when approving has removed every flag', async () => {
  const post = flaggedPost({ isApproved: false }, 'approval');
  press(show(post), APPROVE);
  await settle();

  expect(sent()).toEqual(['PATCH ']);
  expect(isFlagged(post)).toBe(false);
});

describe("another extension's button", () => {
  it.each([
    ['returns nothing', () => undefined],
    ['resolves to nothing', () => Promise.resolve()],
    ['resolves to a model', () => Promise.resolve({})],
  ])('dismisses the flags when its handler %s', async (_, handler) => {
    customAction = handler;

    const post = flaggedPost({ hasCustomAction: true });
    press(show(post), CUSTOM);
    await settle();

    expect(sent()).toEqual(['DELETE /flags']);
    expect(isFlagged(post)).toBe(false);
  });

  it('keeps the flags when its handler resolves false', async () => {
    customAction = () => Promise.resolve(false);

    const post = flaggedPost({ hasCustomAction: true });
    press(show(post), CUSTOM);
    await settle();

    expect(sent()).toEqual([]);
    expect(isFlagged(post)).toBe(true);
  });
});

it('dismisses the flags straight away with the Dismiss button', () => {
  const post = flaggedPost();
  press(show(post), 'flarum-flags.forum.post.dismiss_flag_button');

  expect(sent()).toEqual(['DELETE /flags']);
  expect(isFlagged(post)).toBe(false);
});
