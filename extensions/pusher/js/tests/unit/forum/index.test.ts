import { createRequire } from 'node:module';
import { jest } from '@jest/globals';
import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import Application from 'flarum/common/Application';
import IndexPage from 'flarum/forum/components/IndexPage';
import ItemList from 'flarum/common/utils/ItemList';
import DiscussionListState from 'flarum/forum/states/DiscussionListState';
import Tag from 'ext:flarum/tags/common/models/Tag';

type Handler = (data: unknown) => void;

const sockets: { key: string; handlers: Record<string, Handler> }[] = [];

// By path, as a name would be looked up from @flarum/jest-config, and another
// version of it can be installed there.
jest.unstable_mockModule(createRequire(import.meta.url).resolve('pusher-js'), () => ({
  default: class {
    handlers: Record<string, Handler> = {};

    constructor(public key: string) {
      if (!key) throw new Error('You must pass your app key when you instantiate Pusher.');

      sockets.push(this);
    }

    subscribe() {
      return { bind: () => {} };
    }

    bind(event: string, handler: Handler) {
      this.handlers[event] = handler;
    }

    unbind() {}
  },
}));

const settled = () => new Promise((resolve) => setTimeout(resolve));

beforeAll(async () => {
  await import('../../../src/forum');

  // What the extension adds to mounting is under test, not mounting.
  (Application.prototype as any).mount = () => {};
  bootstrapForum();
  app.boot();
  app.store.models.tags = Tag;
  app.store.pushPayload({
    data: [
      { type: 'tags', id: '3', attributes: { slug: 'cats' } },
      { type: 'tags', id: '13', attributes: { slug: 'dogs' } },
    ],
  } as any);

  jest.spyOn(IndexPage.prototype, 'oninit').mockImplementation(() => {});
  jest.spyOn(IndexPage.prototype, 'toolbarItems').mockImplementation(() => new ItemList());
});

const mount = async (pusherKey: string | null) => {
  sockets.length = 0;
  app.forum.pushAttributes({ pusherKey });
  (Application.prototype as any).mount.call(app);
  await settled();
};

describe('connecting', () => {
  test.each([[null], ['']])('a forum without an app key (%p) does not connect', async (key) => {
    const failed = jest.fn();
    const connected = jest.fn();

    await mount(key);
    app.pusher.then(connected, failed);
    await settled();

    expect(sockets).toHaveLength(0);
    expect(failed).not.toHaveBeenCalled();
    expect(connected).not.toHaveBeenCalled();
  });

  test('a forum with an app key does', async () => {
    await mount('key');

    expect(sockets.map((socket) => socket.key)).toEqual(['key']);
    expect((await app.pusher).pusher).toBe(sockets[0]);
  });
});

describe('new activity on a list', () => {
  const banner = () => {
    const page: IndexPage = Object.create(IndexPage.prototype);

    return page.contentItems().has('pusherNewActivity');
  };

  const open = async (params: Record<string, unknown>) => {
    await mount('key');
    app.pushedUpdates = [];
    app.discussions = new DiscussionListState(params as any);
    IndexPage.prototype.oncreate.call(Object.assign(Object.create(IndexPage.prototype), { element: document.body }), { dom: document.body } as any);
    await settled();
  };

  // The server sends the IDs as numbers.
  const post = (tagIds: number[] | null) => sockets[0].handlers.newPost({ postId: 9, discussionId: 5, tagIds });

  test('a tag page shows activity in its tag', async () => {
    await open({ tags: 'cats' });
    post([13, 3]);

    expect(banner()).toBe(true);
  });

  test('a tag page ignores activity in other tags', async () => {
    await open({ tags: 'cats' });
    post([13]);

    expect(banner()).toBe(false);
  });

  test('the front page shows activity in every tag', async () => {
    await open({});
    post([13]);

    expect(banner()).toBe(true);
  });
});
