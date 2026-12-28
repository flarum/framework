import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import ExportRegistry from '../../../src/common/ExportRegistry';
import { jest } from '@jest/globals';

beforeAll(() => bootstrapForum());

function setOnline(value: boolean): void {
  Object.defineProperty(window.navigator, 'onLine', { value, configurable: true });
}

function flushPromises(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, 0));
}

/**
 * A stand-in for webpack's script loader (`__webpack_require__.l`): invokes
 * the callback with the event produced by the next queued outcome.
 */
function makeScriptLoader(outcomes: ('load' | 'error')[]) {
  const loader = jest.fn((url: string, callback: (event: Event) => void) => {
    const outcome = outcomes.shift() ?? 'load';
    callback(new Event(outcome));
  });

  return loader;
}

async function withManifest<T>(revisions: Record<string, string>, run: () => T | Promise<T>): Promise<T> {
  const manifest = document.createElement('script');
  manifest.id = 'flarum-rev-manifest';
  manifest.type = 'application/json';
  manifest.textContent = JSON.stringify(revisions);
  document.body.appendChild(manifest);

  try {
    return await run();
  } finally {
    manifest.remove();
  }
}

function withForumAttributes<T>(run: () => T): T {
  const attributes: Record<string, string> = {
    jsChunksBaseUrl: 'https://cdn.example.com/assets/js',
    assetsBaseUrl: 'https://cdn.example.com/assets',
  };
  const forum = (app as any).forum;
  (app as any).forum = { attribute: (key: string) => attributes[key] };

  try {
    return run();
  } finally {
    (app as any).forum = forum;
  }
}

let warnSpy: ReturnType<typeof jest.spyOn>;

beforeEach(() => {
  setOnline(true);

  // Most tests don't register their chunk, which the registry warns about.
  warnSpy = jest.spyOn(console, 'warn').mockImplementation(() => {});
});

afterEach(() => {
  warnSpy.mockRestore();
});

describe('ExportRegistry#loadChunk', () => {
  it('completes a successful chunk load', async () => {
    const registry = new ExportRegistry();
    const original = makeScriptLoader(['load']);
    const done = jest.fn();

    await registry.loadChunk(original as any, '/chunk.js', done as any, 0, 'test-chunk');

    expect(original).toHaveBeenCalledTimes(1);
    expect(done).toHaveBeenCalledTimes(1);
    expect((done.mock.calls[0][0] as Event).type).toBe('load');

    // An unregistered chunk warns and falls back to the URL passed in.
    expect(warnSpy).toHaveBeenCalledWith(expect.stringContaining('No chunk by the ID'));
    expect(original).toHaveBeenCalledWith('/chunk.js', expect.any(Function), 0, 'test-chunk');
  });

  it('reports a chunk load failure while the browser is online', async () => {
    const registry = new ExportRegistry();
    const original = makeScriptLoader(['error']);
    const done = jest.fn();

    await registry.loadChunk(original as any, '/chunk.js', done as any, 0, 'test-chunk');

    expect(original).toHaveBeenCalledTimes(1);
    expect(done).toHaveBeenCalledTimes(1);
    expect((done.mock.calls[0][0] as Event).type).toBe('error');
  });

  it('retries a chunk load that failed while offline once the connection is restored', async () => {
    const registry = new ExportRegistry();
    const original = makeScriptLoader(['error', 'load']);
    const done = jest.fn();

    setOnline(false);
    await registry.loadChunk(original as any, '/chunk.js', done as any, 0, 'test-chunk');

    // The failure is held back, not reported.
    expect(original).toHaveBeenCalledTimes(1);
    expect(done).not.toHaveBeenCalled();

    setOnline(true);
    window.dispatchEvent(new Event('online'));
    await flushPromises();

    expect(original).toHaveBeenCalledTimes(2);
    expect(done).toHaveBeenCalledTimes(1);
    expect((done.mock.calls[0][0] as Event).type).toBe('load');
  });

  it('keeps retrying while the browser remains offline', async () => {
    const registry = new ExportRegistry();
    const done = jest.fn();

    // The retry fails again while offline; only the third attempt succeeds.
    const original = jest.fn((url: string, callback: (event: Event) => void) => {
      if (original.mock.calls.length < 3) {
        setOnline(false);
        callback(new Event('error'));
      } else {
        callback(new Event('load'));
      }
    });

    setOnline(false);
    await registry.loadChunk(original as any, '/chunk.js', done as any, 0, 'test-chunk');

    setOnline(true);
    window.dispatchEvent(new Event('online'));
    await flushPromises();

    expect(original).toHaveBeenCalledTimes(2);
    expect(done).not.toHaveBeenCalled();

    setOnline(true);
    window.dispatchEvent(new Event('online'));
    await flushPromises();

    expect(original).toHaveBeenCalledTimes(3);
    expect(done).toHaveBeenCalledTimes(1);
    expect((done.mock.calls[0][0] as Event).type).toBe('load');
  });
});

describe('ExportRegistry chunk ids shared between builds (#5027)', () => {
  // Chunk ids are hashed per build, so two extensions can both emit a chunk
  // 371. Resolved by id alone, one of them loaded the other's file.
  function registryWithCollision(): ExportRegistry {
    const registry = new ExportRegistry();

    registry.addChunkModule(371, 440, 'flarum-tags', 'forum/components/TagDiscussionModal');
    registry.addChunkModule(371, 440, 'flarum-tags', 'common/components/TagSelectionModal');
    registry.addChunkModule(371, 544, 'flarum-deck', 'forum/utils/loadSortable');

    return registry;
  }

  it('resolves each namespace to its own chunk', () => {
    const registry = registryWithCollision();

    expect(registry.getChunk(371, 'flarum-tags')?.urlPath).toBe('forum/components/TagDiscussionModal');
    expect(registry.getChunk(371, 'flarum-deck')?.urlPath).toBe('forum/utils/loadSortable');
  });

  it("keeps each namespace's modules on its own chunk", () => {
    const registry = registryWithCollision();

    expect(registry.getChunk(371, 'flarum-tags')?.modules).toEqual(['forum/components/TagDiscussionModal', 'common/components/TagSelectionModal']);
    expect(registry.getChunk(371, 'flarum-deck')?.modules).toEqual(['forum/utils/loadSortable']);
  });

  it('matches older bundles, which send no namespace, by the file name webpack asked for', () => {
    const registry = registryWithCollision();

    expect(registry.getChunk(371, undefined, 'https://example.com/assets/forum/utils/loadSortable.js')?.namespace).toBe('flarum-deck');
    expect(registry.getChunk(371, undefined, 'https://example.com/assets/forum/components/TagDiscussionModal.js?v=1')?.namespace).toBe('flarum-tags');
  });

  it('falls back to the first chunk registered under the id', () => {
    const registry = registryWithCollision();

    expect(registry.getChunk(371)?.namespace).toBe('flarum-tags');
    expect(registry.getChunk(371, undefined, 'https://example.com/assets/forum/unknown.js')?.namespace).toBe('flarum-tags');
  });

  it('loads a colliding chunk from the extension asking for it', async () => {
    const registry = registryWithCollision();
    const original = makeScriptLoader(['load']);
    const done = jest.fn(() => Promise.resolve());

    await withManifest({ 'js/flarum-deck/forum/utils/loadSortable.js': 'abc123' }, () =>
      withForumAttributes(() =>
        registry.loadChunk(original as any, 'https://cdn.example.com/assets/forum/utils/loadSortable.js', done as any, 0, 371, 'flarum-deck')
      )
    );

    expect(original).toHaveBeenCalledWith(
      'https://cdn.example.com/assets/js/flarum-deck/forum/utils/loadSortable.abc123.js',
      expect.any(Function),
      0,
      371
    );
  });
});

describe('ExportRegistry chunks that are not registered yet (#5103)', () => {
  // RegisterAsyncChunksPlugin appends its `addChunkModule` calls to the module
  // holding the import. When that module is itself an async chunk — a lazy
  // import inside a lazily-loaded component — the registrations only run once
  // that chunk has loaded, which is after the registry is asked for its URL.
  //
  // Webpack's own URL is no help there: with automatic publicPath it resolves
  // the chunk against the directory the entry bundle came from, so a forum
  // serving chunks from `assets/js/<namespace>/` (S3, a CDN prefix, a
  // subdirectory install) gets a URL one directory tree too shallow. On a flat
  // local-disk forum the same wrong URL happens to land on the file, which is
  // why this stayed hidden.
  //
  // The namespace is known even when the chunk is not registered, and webpack
  // names the file after the chunk's url path, so the correct URL can be
  // rebuilt from the two.
  it('rebuilds the url of an unregistered chunk from its namespace', async () => {
    const registry = new ExportRegistry();
    const original = makeScriptLoader(['load']);
    const done = jest.fn(() => Promise.resolve());

    await withManifest({ 'js/flarum-deck/forum/components/DeckPickerModal.js': 'abc123' }, () =>
      withForumAttributes(() =>
        registry.loadChunk(
          original as any,
          // What webpack asks for: the entry bundle's directory plus the chunk
          // file name, with no `js/<namespace>` in between.
          'https://cdn.example.com/assets/forum/components/DeckPickerModal.js',
          done as any,
          0,
          436,
          'flarum-deck'
        )
      )
    );

    expect(original).toHaveBeenCalledWith(
      'https://cdn.example.com/assets/js/flarum-deck/forum/components/DeckPickerModal.abc123.js',
      expect.any(Function),
      0,
      436
    );
  });

  it('keeps the query string off the rebuilt url', async () => {
    const registry = new ExportRegistry();
    const original = makeScriptLoader(['load']);
    const done = jest.fn(() => Promise.resolve());

    await withManifest({ 'js/flarum-deck/forum/components/DeckPickerModal.js': 'abc123' }, () =>
      withForumAttributes(() =>
        registry.loadChunk(
          original as any,
          'https://cdn.example.com/assets/forum/components/DeckPickerModal.js?v=abc123',
          done as any,
          0,
          436,
          'flarum-deck'
        )
      )
    );

    expect(original).toHaveBeenCalledWith(
      'https://cdn.example.com/assets/js/flarum-deck/forum/components/DeckPickerModal.abc123.js',
      expect.any(Function),
      0,
      436
    );
  });

  it('leaves the url alone when no namespace was given', async () => {
    // Bundles built before the namespace was passed (flarum-webpack-config
    // 3.0.4 and earlier) have nothing to rebuild from, so the url webpack
    // computed is still the best available answer.
    const registry = new ExportRegistry();
    const original = makeScriptLoader(['load']);
    const done = jest.fn(() => Promise.resolve());

    await withForumAttributes(() =>
      registry.loadChunk(original as any, 'https://cdn.example.com/assets/forum/components/Unknown.js', done as any, 0, 436)
    );

    expect(original).toHaveBeenCalledWith('https://cdn.example.com/assets/forum/components/Unknown.js', expect.any(Function), 0, 436);
  });

  it('prefers a registered chunk over rebuilding', async () => {
    const registry = new ExportRegistry();
    registry.addChunkModule(436, 500, 'flarum-deck', 'forum/components/DeckPickerModal');

    const original = makeScriptLoader(['load']);
    const done = jest.fn(() => Promise.resolve());

    await withManifest({ 'js/flarum-deck/forum/components/DeckPickerModal.js': 'abc123' }, () =>
      withForumAttributes(() =>
        registry.loadChunk(original as any, 'https://cdn.example.com/assets/whatever/it/asked/for.js', done as any, 0, 436, 'flarum-deck')
      )
    );

    expect(original).toHaveBeenCalledWith(
      'https://cdn.example.com/assets/js/flarum-deck/forum/components/DeckPickerModal.abc123.js',
      expect.any(Function),
      0,
      436
    );
  });
});

describe('ExportRegistry chunks the page has no revision for (#5676)', () => {
  // Bare names were written by builds before #5415 and hold their module ids.
  function failedLoad(original: jest.Mock, done: jest.Mock) {
    expect(original).not.toHaveBeenCalled();
    expect(done).toHaveBeenCalledTimes(1);

    return done.mock.calls[0][0] as { type: string; target: { src: string } };
  }

  it('fails a registered chunk rather than loading it by its bare name', async () => {
    const registry = new ExportRegistry();
    registry.addChunkModule(366, 8139, 'core', 'forum/components/Composer');

    const original = makeScriptLoader(['load']);
    const done = jest.fn();

    await withManifest({ 'js/core/forum/components/ReplyComposer.js': 'abc123' }, () =>
      withForumAttributes(() =>
        registry.loadChunk(original as any, 'https://cdn.example.com/assets/forum/components/Composer.js', done as any, 0, 366, 'core')
      )
    );

    const event = failedLoad(original, done);
    expect(event.type).toBe('missing');
    expect(event.target.src).toBe('https://cdn.example.com/assets/js/core/forum/components/Composer.js');
  });

  it('fails an unregistered chunk rather than loading it by its bare name', async () => {
    const registry = new ExportRegistry();
    const original = makeScriptLoader(['load']);
    const done = jest.fn();

    await withManifest({}, () =>
      withForumAttributes(() =>
        registry.loadChunk(original as any, 'https://cdn.example.com/assets/forum/components/DeckPickerModal.js', done as any, 0, 436, 'flarum-deck')
      )
    );

    expect(failedLoad(original, done).target.src).toBe('https://cdn.example.com/assets/js/flarum-deck/forum/components/DeckPickerModal.js');
  });

  it('fails a chunk an older bundle finds by its file name rather than loading it by its bare name', async () => {
    const registry = new ExportRegistry();
    registry.addChunkModule(436, 500, 'flarum-deck', 'forum/components/DeckPickerModal');

    const original = makeScriptLoader(['load']);
    const done = jest.fn();

    await withManifest({}, () =>
      withForumAttributes(() =>
        registry.loadChunk(original as any, 'https://cdn.example.com/assets/forum/components/DeckPickerModal.js', done as any, 0, 436)
      )
    );

    expect(failedLoad(original, done).target.src).toBe('https://cdn.example.com/assets/js/flarum-deck/forum/components/DeckPickerModal.js');
  });

  it('clears the loading indicator when it fails a chunk', async () => {
    const registry = new ExportRegistry();
    const clearLoading = jest.spyOn((app as any).alerts, 'clearLoading');

    try {
      await withManifest({}, () =>
        withForumAttributes(() =>
          registry.loadChunk(
            makeScriptLoader(['load']) as any,
            'https://cdn.example.com/assets/forum/components/DeckPickerModal.js',
            jest.fn() as any,
            0,
            436,
            'flarum-deck'
          )
        )
      );

      expect(clearLoading).toHaveBeenCalled();
    } finally {
      clearLoading.mockRestore();
    }
  });
});

describe('ExportRegistry#inBackground', () => {
  /**
   * The parts of webpack's runtime a chunk load goes through: a second import
   * of a chunk in flight shares its promise and never reaches the loader, a
   * chunk resolves while its script runs, before the script's load event, and
   * flarum-webpack-config wraps the loader again on every import.
   */
  function makeRuntime(registry: ExportRegistry, namespace = 'core') {
    const requests: { chunkId: string; callback: (event: Event) => void }[] = [];
    const installed: Record<string, any> = {};
    const runtime: any = {
      f: {},
      l: (url: string, callback: (event: Event) => void, key: any, chunkId: string) => requests.push({ chunkId, callback }),
    };

    runtime.f.compat = () => {
      const original = runtime.l;
      runtime.l = (url: string, done: any, key: any, chunkId: any) => registry.loadChunk(original, url, done, key, chunkId, namespace);
    };
    runtime.f.j = (chunkId: string, promises: Promise<void>[]) => {
      if (installed[chunkId] === 0) return;

      if (!installed[chunkId]) {
        let settle: any;
        const promise = new Promise<void>((resolve, reject) => (settle = { resolve, reject }));
        installed[chunkId] = { promise, ...settle };
        runtime.l(
          `/${chunkId}.js`,
          () => {
            if (installed[chunkId] === 0) return;
            installed[chunkId] = undefined;
            settle.reject(new Error('ChunkLoadError'));
          },
          `chunk-${chunkId}`,
          chunkId
        );
      }

      promises.push(installed[chunkId].promise);
    };

    (registry as any)._webpack_runtimes[namespace] = runtime;

    const load = (chunkId: string) => {
      const promises: Promise<void>[] = [];
      Object.keys(runtime.f).forEach((key) => runtime.f[key](chunkId, promises));
      return Promise.all(promises);
    };

    const respond = async (type: 'load' | 'error' = 'load') => {
      const { chunkId, callback } = requests.shift()!;

      if (type === 'load') {
        installed[chunkId].resolve();
        installed[chunkId] = 0;
        // Everything awaiting the chunk runs before its load event.
        for (let i = 0; i < 100; i++) await Promise.resolve();
      }

      callback(new Event(type));
    };

    return { load, respond };
  }

  const pool = () => (app as any).alerts.loadingPool;

  afterEach(() => expect(pool()).toBe(0));

  it('does not announce a chunk loaded in the background', async () => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);

    const chunk = registry.inBackground(() => load('a'));
    expect(pool()).toBe(0);

    await respond();
    await chunk;
  });

  it('announces a chunk someone is waiting for while another loads in the background', async () => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);

    registry.inBackground(() => load('a'));
    const wanted = load('b');
    expect(pool()).toBeGreaterThan(0);

    await respond();
    expect(pool()).toBeGreaterThan(0);
    await respond();
    await wanted;
  });

  it('announces a background chunk once someone asks for it', async () => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);

    registry.inBackground(() => load('earlier'));
    registry.inBackground(() => load('a'));
    load('a');
    load('a');
    expect(pool()).toBe(1);

    await respond();
    expect(pool()).toBe(1);
    await respond();
  });

  it('stays quiet when a second background load asks for the same chunk', async () => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);

    registry.inBackground(() => load('a'));
    registry.inBackground(() => load('a'));
    expect(pool()).toBe(0);

    await respond();
  });

  it('stays quiet for a chunk loaded after another in the same loader', async () => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);

    const chunks = registry.inBackground(async () => {
      await load('parent');
      await load('child');
    });
    await respond();
    await flushPromises();
    expect(pool()).toBe(0);

    const wanted = load('b');
    expect(pool()).toBeGreaterThan(0);

    await respond();
    await respond();
    await Promise.all([chunks, wanted]);
  });

  it.each([false, true])('announces a retry after a background load failed (asked for meanwhile: %s)', async (asked) => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);

    const failed = [registry.inBackground(() => load('a'))];
    if (asked) failed.push(load('a'));
    await respond('error');
    await Promise.all(failed.map((chunk) => expect(chunk).rejects.toThrow('ChunkLoadError')));
    await flushPromises();
    expect(pool()).toBe(0);

    const retried = load('a');
    expect(pool()).toBeGreaterThan(0);
    await respond();
    await retried;
  });

  it('can be asked for while it waits for the connection', async () => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);

    setOnline(false);
    registry.inBackground(() => load('earlier'));
    await respond();
    await flushPromises();
    const chunk = registry.inBackground(() => load('a'));
    await respond('error');
    expect(pool()).toBe(0);

    load('a');
    expect(pool()).toBe(1);

    setOnline(true);
    window.dispatchEvent(new Event('online'));
    expect(pool()).toBe(1);
    await respond();
    await chunk;
  });

  it('tells apart chunks of two builds that share an id', async () => {
    const registry = new ExportRegistry();
    const core = makeRuntime(registry);
    const extension = makeRuntime(registry, 'acme-thing');

    registry.inBackground(() => core.load('a'));
    registry.inBackground(() => extension.load('a'));
    extension.load('a');
    expect(pool()).toBe(1);

    await core.respond();
    expect(pool()).toBe(1);
    await extension.respond();
  });

  it('stays quiet for a chunk loaded after one that was already there', async () => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);

    const parent = load('parent');
    await respond();
    await parent;

    const chunks = registry.inBackground(async () => {
      await load('parent');
      await load('child');
    });
    await flushPromises();
    expect(pool()).toBe(0);

    await respond();
    await chunks;
  });

  it('stays quiet for a chunk loaded after a module that was never split out', async () => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);
    registry.add('acme-thing', 'forum/Parent', class Parent {});

    const chunks = registry.inBackground(async () => {
      await registry.asyncModuleImport('ext:acme/thing/forum/Parent');
      await load('child');
    });
    await flushPromises();
    expect(pool()).toBe(0);

    await respond();
    await chunks;
  });

  it('announces a chunk asked for right after another arrived in the background', async () => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);

    registry.inBackground(() => load('earlier'));
    registry.inBackground(() => load('a'));
    await respond();
    load('a');
    load('b');
    const waiting = pool();
    await respond();
    await respond();

    expect(waiting).toBeGreaterThan(1);
  });

  it('announces what follows a chunk that someone waits for and the background asks for too', async () => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);

    registry.inBackground(() => load('parent'));
    const wanted = load('parent').then(() => load('child'));
    await respond();
    expect(pool()).toBeGreaterThan(0);

    await respond();
    await wanted;
  });

  it('announces a load whose build cannot say when its chunk is asked for', async () => {
    const registry = new ExportRegistry();
    let respond: any;
    const original = (url: string, callback: any) => (respond = callback);

    registry.inBackground(() => registry.loadChunk(original as any, '/chunk.js', jest.fn() as any, 0, 'a'));
    expect(pool()).toBe(1);

    respond(new Event('load'));
  });

  it('announces loads again after a loader throws', async () => {
    const registry = new ExportRegistry();
    const { load, respond } = makeRuntime(registry);

    expect(() =>
      registry.inBackground(() => {
        throw new Error('no loader');
      })
    ).toThrow('no loader');

    load('a');
    expect(pool()).toBeGreaterThan(0);
    await respond();
  });
});

describe('ExportRegistry#asyncModuleImport', () => {
  // `import('ext:…')` compiles to asyncModuleImport, which loads the chunk the
  // module was split into. A module can just as well sit in its extension's
  // main bundle — fof/upload's Uploader does, and fof/seo imports it lazily —
  // in which case there is no chunk, but the module is already loaded.
  it('resolves a module another bundle has already loaded', async () => {
    const registry = new ExportRegistry();
    class Uploader {}

    registry.add('fof-upload', 'forum/handler/Uploader', { default: Uploader });

    const module = await registry.asyncModuleImport('ext:fof/upload/forum/handler/Uploader');

    expect(module.default).toBe(Uploader);
  });

  it('gives a loaded module without a default export the shape an imported chunk has', async () => {
    const registry = new ExportRegistry();
    const helpers = { format: () => 'formatted' };

    registry.add('acme-thing', 'forum/utils/helpers', helpers);

    const module = await registry.asyncModuleImport('ext:acme/thing/forum/utils/helpers');

    expect(module.format()).toBe('formatted');
    expect(module.default).toBe(module);
  });

  it('still fails for a module that is neither loaded nor in a chunk', async () => {
    const registry = new ExportRegistry();

    await expect(registry.asyncModuleImport('ext:acme/thing/forum/missing')).rejects.toThrow('No chunk found for module acme-thing:forum/missing');
  });

  it("still loads a module that is in a chunk through its build's runtime, even once it is loaded", async () => {
    const registry = new ExportRegistry();
    class Modal {}

    registry.addChunkModule(12, 34, 'acme-thing', 'forum/components/Modal');
    registry.add('acme-thing', 'forum/components/Modal', { default: Modal });

    const runtime: any = jest.fn();
    runtime.e = jest.fn(() => Promise.resolve());
    (registry as any)._webpack_runtimes['acme-thing'] = runtime;

    const module = await registry.asyncModuleImport('ext:acme/thing/forum/components/Modal');

    expect(runtime.e).toHaveBeenCalledWith('12');
    expect(runtime.mock.calls[0][0]).toBe('34');
    expect(module.default).toBe(Modal);
  });

  function registerInChunk(registry: ExportRegistry, id: string, object: any) {
    registry.addChunkModule(12, 34, 'acme-thing', id);
    registry.add('acme-thing', id, object);

    const runtime: any = jest.fn();
    runtime.e = jest.fn(() => Promise.resolve());
    (registry as any)._webpack_runtimes['acme-thing'] = runtime;
  }

  function registerInBundle(registry: ExportRegistry, id: string, object: any) {
    registry.add('acme-thing', id, object);
  }

  describe.each([
    ['in a chunk', registerInChunk],
    ['in a loaded bundle', registerInBundle],
  ])('for a module %s', (_, register) => {
    it('resolves a subclass with itself after its parent was imported', async () => {
      const registry = new ExportRegistry();
      class Parent {}
      class Child extends Parent {}
      class Grandchild extends Child {}

      register(registry, 'forum/Parent', Parent);
      register(registry, 'forum/Child', Child);
      register(registry, 'forum/Grandchild', Grandchild);

      expect((await registry.asyncModuleImport('ext:acme/thing/forum/Parent')).default).toBe(Parent);
      expect((await registry.asyncModuleImport('ext:acme/thing/forum/Child')).default).toBe(Child);
      expect((await registry.asyncModuleImport('ext:acme/thing/forum/Grandchild')).default).toBe(Grandchild);
      expect((await registry.asyncModuleImport('ext:acme/thing/forum/Parent')).default).toBe(Parent);
    });

    it('resolves a subclass with itself when it inherits a read-only default', async () => {
      const registry = new ExportRegistry();
      class Parent {
        static get default() {
          return Parent;
        }
      }
      class Child extends Parent {}

      register(registry, 'forum/Child', Child);

      expect((await registry.asyncModuleImport('ext:acme/thing/forum/Child')).default).toBe(Child);
    });

    it("keeps a module's own default export", async () => {
      const registry = new ExportRegistry();
      class Modal {}
      const module = Object.defineProperty({}, 'default', { enumerable: true, get: () => Modal });

      register(registry, 'forum/Modal', module);

      const imported = await registry.asyncModuleImport('ext:acme/thing/forum/Modal');

      expect(imported).toBe(module);
      expect(imported.default).toBe(Modal);
    });

    it('wraps an export that cannot take a default property', async () => {
      const registry = new ExportRegistry();
      const frozen = Object.freeze({ limit: 10 });

      register(registry, 'common/constants', frozen);
      register(registry, 'common/greeting', 'hello');

      expect((await registry.asyncModuleImport('ext:acme/thing/common/constants')).default).toBe(frozen);
      expect((await registry.asyncModuleImport('ext:acme/thing/common/greeting')).default).toBe('hello');
    });
  });

  it('fails for a chunk that loads without registering its module', async () => {
    const registry = new ExportRegistry();

    registerInChunk(registry, 'forum/missing', {});
    registry.moduleExports.clear();

    await expect(registry.asyncModuleImport('ext:acme/thing/forum/missing')).rejects.toThrow();
  });
});
