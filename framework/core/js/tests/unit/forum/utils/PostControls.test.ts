import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../../src/forum/app';
import Post from '../../../../src/common/models/Post';
import PostControls from '../../../../src/forum/utils/PostControls';
import { jest } from '@jest/globals';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

afterEach(() => jest.restoreAllMocks());

let lastId = 0;

function makePost(): Post {
  const id = String(++lastId);

  app.store.pushPayload({
    data: {
      type: 'posts',
      id,
      attributes: { number: 2, contentType: 'comment' },
      relationships: { discussion: { data: { type: 'discussions', id: '1' } } },
    },
    included: [
      { type: 'discussions', id: '1', attributes: { title: 'Discussion' }, relationships: { posts: { data: [{ type: 'posts', id: '9999' }] } } },
    ],
  } as any);

  return app.store.getById<Post>('posts', id)!;
}

describe.each(['hideAction', 'deleteAction'] as const)('%s', (action) => {
  const run = (post: Post) => (PostControls as any)[action].call(post);

  it('resolves false without a request when it is not confirmed', async () => {
    jest.spyOn(app, 'confirm').mockResolvedValue(false);
    const request = jest.spyOn(app, 'request');

    await expect(run(makePost())).resolves.toBe(false);
    expect(request).not.toHaveBeenCalled();
  });

  it('resolves to nothing once it is done', async () => {
    jest.spyOn(app, 'confirm').mockResolvedValue(true);
    jest.spyOn(app, 'request').mockImplementation((async ({ method, body }: any) => (method === 'PATCH' ? { data: body.data } : undefined)) as any);

    await expect(run(makePost())).resolves.toBeUndefined();
  });
});

it('deleteAction resolves false when the request fails', async () => {
  jest.spyOn(app, 'confirm').mockResolvedValue(true);
  jest.spyOn(app, 'request').mockRejectedValue(new Error('500'));
  const post = makePost();
  const context = { loading: false };

  await expect((PostControls as any).deleteAction.call(post, context)).resolves.toBe(false);
  expect(post.exists).toBe(true);
  expect(context.loading).toBe(false);
});

it.each([
  ['hideAction', null],
  ['restoreAction', '2026-10-01T10:00:00+00:00'],
])('%s rejects and puts the post back as it was when the request fails', async (action, hiddenAt) => {
  jest.spyOn(app, 'confirm').mockResolvedValue(true);
  jest.spyOn(app, 'request').mockRejectedValue(new Error('500'));
  const post = makePost();
  post.pushData({ attributes: { hiddenAt }, relationships: hiddenAt ? { hiddenUser: app.session.user! } : {} });
  const hiddenUser = post.hiddenUser();

  await expect((PostControls as any)[action].call(post)).rejects.toThrow('500');
  expect(post.isHidden()).toBe(!!hiddenAt);
  expect(post.hiddenUser()).toBe(hiddenUser);
});
