import { jest } from '@jest/globals';
import ExternalAssetManager from '../../../src/common/ExternalAssetManager';
import ExternalAssetsExtender from '../../../src/common/extenders/ExternalAssets';

describe('ExternalAssetManager', () => {
  let manager: ExternalAssetManager;

  beforeEach(() => {
    manager = new ExternalAssetManager();
    document.head.innerHTML = '';
    delete (window as any).MockLib;
    delete (window as any).Nested;
  });

  const originalFetch = globalThis.fetch;

  afterEach(() => {
    jest.useRealTimers();
    globalThis.fetch = originalFetch;
    delete (window as any).MockLib;
    delete (window as any).Nested;
  });

  test('loads a script and resolves a top-level or dotted global', async () => {
    const promise = manager.loadScript('https://cdn.example.com/lib.js', {
      id: 'mock-lib',
      global: 'Nested.MockLib',
      module: true,
      nonce: 'abc123',
    });

    const script = document.head.querySelector('script[data-flarum-asset-id="mock-lib"]') as HTMLScriptElement;
    expect(script).not.toBeNull();
    expect(script.src).toBe('https://cdn.example.com/lib.js');
    expect(script.type).toBe('module');
    expect(script.nonce).toBe('abc123');

    (window as any).Nested = { MockLib: { version: 2 } };
    script.dispatchEvent(new Event('load'));

    await expect(promise).resolves.toEqual({ version: 2 });
  });

  test('resolves immediately when the global already exists', async () => {
    (window as any).MockLib = { ready: true };

    const result = await manager.loadScript('https://cdn.example.com/lib.js', {
      id: 'mock-lib',
      global: 'MockLib',
    });

    expect(result).toEqual({ ready: true });
    expect(document.head.querySelectorAll('script')).toHaveLength(0);
  });

  test('loads a stylesheet with SRI and auto-sets crossOrigin to anonymous', async () => {
    const promise = manager.loadStyle({ url: 'https://cdn.example.com/lib.css', integrity: 'sha384-abc' }, { id: 'mock-css', nonce: 'css-nonce' });

    const link = document.head.querySelector('link[data-flarum-asset-id="mock-css"]') as HTMLLinkElement;
    expect(link).not.toBeNull();
    expect(link.rel).toBe('stylesheet');
    expect(link.href).toBe('https://cdn.example.com/lib.css');
    expect(link.integrity).toBe('sha384-abc');
    expect(link.crossOrigin).toBe('anonymous');
    expect(link.nonce).toBe('css-nonce');

    link.dispatchEvent(new Event('load'));
    await expect(promise).resolves.toBeUndefined();
  });

  test('reuses an existing stylesheet that already has a sheet', async () => {
    const existing = document.createElement('link');
    existing.rel = 'stylesheet';
    existing.href = 'https://cdn.example.com/existing.css';
    Object.defineProperty(existing, 'sheet', { value: {}, configurable: true });
    document.head.appendChild(existing);

    await expect(manager.loadStyle('https://cdn.example.com/existing.css')).resolves.toBeUndefined();
    expect(document.head.querySelectorAll('link')).toHaveLength(1);
  });

  test('deduplicates concurrent script loads into one DOM element', async () => {
    const p1 = manager.loadScript('https://cdn.example.com/shared.js', { id: 'shared', global: 'MockLib' });
    const p2 = manager.loadScript('https://cdn.example.com/shared.js', { id: 'shared', global: 'MockLib' });

    expect(p1).toBe(p2);
    const scripts = document.head.querySelectorAll('script[data-flarum-asset-id="shared"]');
    expect(scripts).toHaveLength(1);

    (window as any).MockLib = 'ok';
    scripts[0].dispatchEvent(new Event('load'));

    await expect(Promise.all([p1, p2])).resolves.toEqual(['ok', 'ok']);
  });

  test('falls back to the next source on error and removes the failed element', async () => {
    const promise = manager.loadScript(
      [
        { url: 'https://primary.example.com/lib.js', integrity: 'sha384-primary' },
        { url: 'https://fallback.example.com/lib.js', integrity: 'sha384-fallback' },
      ],
      { id: 'fallback-lib', global: 'MockLib' }
    );

    const first = document.head.querySelector('script') as HTMLScriptElement;
    expect(first.src).toBe('https://primary.example.com/lib.js');
    expect(first.integrity).toBe('sha384-primary');
    expect(first.crossOrigin).toBe('anonymous');

    first.dispatchEvent(new Event('error'));
    await Promise.resolve();
    await Promise.resolve();

    expect(document.head.contains(first)).toBe(false);

    const second = document.head.querySelector('script') as HTMLScriptElement;
    expect(second).not.toBeNull();
    expect(second.src).toBe('https://fallback.example.com/lib.js');
    expect(second.integrity).toBe('sha384-fallback');

    (window as any).MockLib = 'recovered';
    second.dispatchEvent(new Event('load'));

    await expect(promise).resolves.toBe('recovered');
  });

  test('falls back to the next source when the first source times out', async () => {
    jest.useFakeTimers();

    const promise = manager.loadScript(['https://slow.example.com/lib.js', 'https://fast.example.com/lib.js'], {
      id: 'timeout-lib',
      global: 'MockLib',
      timeout: 500,
    });

    const first = document.head.querySelector('script') as HTMLScriptElement;
    expect(first.src).toBe('https://slow.example.com/lib.js');

    jest.advanceTimersByTime(500);
    await Promise.resolve();
    await Promise.resolve();

    expect(document.head.contains(first)).toBe(false);

    const second = document.head.querySelector('script') as HTMLScriptElement;
    expect(second).not.toBeNull();
    expect(second.src).toBe('https://fast.example.com/lib.js');

    (window as any).MockLib = 'fast-ok';
    second.dispatchEvent(new Event('load'));

    await expect(promise).resolves.toBe('fast-ok');
  });

  test('recovers after all sources fail so a subsequent attempt can succeed', async () => {
    const firstAttempt = manager.loadScript(['https://bad1.example.com/a.js', 'https://bad2.example.com/a.js'], {
      id: 'retry-lib',
      global: 'MockLib',
    });

    (document.head.querySelector('script') as HTMLScriptElement).dispatchEvent(new Event('error'));
    await Promise.resolve();
    await Promise.resolve();
    (document.head.querySelector('script') as HTMLScriptElement).dispatchEvent(new Event('error'));

    await expect(firstAttempt).rejects.toThrow("External script 'retry-lib' failed to load from all sources");

    const secondAttempt = manager.loadScript(['https://bad1.example.com/a.js'], {
      id: 'retry-lib',
      global: 'MockLib',
    });

    const retryScript = document.head.querySelector('script') as HTMLScriptElement;
    expect(retryScript).not.toBeNull();
    (window as any).MockLib = 'retried';
    retryScript.dispatchEvent(new Event('load'));

    await expect(secondAttempt).resolves.toBe('retried');
  });

  test('hydrates server-resolved assets and allows JS overrides', async () => {
    manager.hydrate({
      timeout: 4000,
      assets: {
        'php-asset': {
          id: 'php-asset',
          type: 'script',
          global: 'MockLib',
          sources: [{ url: 'https://primary.example.com/npm/a.js' }, { url: 'https://cdn.jsdelivr.net/npm/a.js' }],
        },
      },
    });

    const loadPromise = manager.load('php-asset');
    const script = document.head.querySelector('script[data-flarum-asset-id="php-asset"]') as HTMLScriptElement;
    expect(script.src).toBe('https://primary.example.com/npm/a.js');
    (window as any).MockLib = 'server-ok';
    script.dispatchEvent(new Event('load'));
    await expect(loadPromise).resolves.toBe('server-ok');

    // A JS override on a fresh manager replaces hydrated sources.
    const overrideManager = new ExternalAssetManager();
    overrideManager.hydrate({
      assets: {
        katex: {
          id: 'katex',
          type: 'script',
          global: 'MockLib',
          sources: [{ url: 'https://original.example.com/katex.js' }],
        },
      },
    });
    overrideManager.override('katex', 'https://override.example.com/katex.js');
    document.head.innerHTML = '';
    delete (window as any).MockLib;

    const overriddenPromise = overrideManager.load('katex');
    const overriddenScript = document.head.querySelector('script[data-flarum-asset-id="katex"]') as HTMLScriptElement;
    expect(overriddenScript.src).toBe('https://override.example.com/katex.js');
    (window as any).MockLib = 'override-ok';
    overriddenScript.dispatchEvent(new Event('load'));
    await expect(overriddenPromise).resolves.toBe('override-ok');
  });

  test('rejects unsafe asset URLs', async () => {
    await expect(manager.loadScript('javascript:alert(1)')).rejects.toThrow('External asset URL');
    await expect(manager.loadScript('data:text/javascript,alert(1)')).rejects.toThrow('External asset URL');
    await expect(manager.loadScript('//evil.example.com/x.js')).rejects.toThrow('External asset URL');
  });

  test('falls back when a script loads without defining the expected global', async () => {
    const promise = manager.loadScript(['https://broken-portal.example.com/lib.js', 'https://good.example.com/lib.js'], {
      id: 'strict-global',
      global: 'MockLib',
    });

    const first = document.head.querySelector('script') as HTMLScriptElement;
    // Fires load without setting window.MockLib (e.g. captive portal HTML).
    first.dispatchEvent(new Event('load'));
    await Promise.resolve();
    await Promise.resolve();

    expect(document.head.contains(first)).toBe(false);

    const second = document.head.querySelector('script') as HTMLScriptElement;
    expect(second).not.toBeNull();
    expect(second.src).toBe('https://good.example.com/lib.js');

    (window as any).MockLib = { ok: true };
    second.dispatchEvent(new Event('load'));

    await expect(promise).resolves.toEqual({ ok: true });
  });

  test('interpolates {param} templates, falls back on HTTP error/timeout, caches per param, and passes SRI', async () => {
    manager.hydrate({
      assets: {
        emojibase: {
          id: 'emojibase',
          type: 'json',
          sources: [
            {
              url: 'https://cdn.jsdelivr.net/npm/emojibase-data@15.3.2/{locale}/compact.json',
              integrity: 'sha384-data',
            },
          ],
        },
      },
    });

    expect(manager.resolveSources('https://cdn.jsdelivr.net/npm/emojibase-data@15.3.2/{locale}/compact.json', { locale: 'zh' })).toEqual([
      { url: 'https://cdn.jsdelivr.net/npm/emojibase-data@15.3.2/zh/compact.json' },
    ]);

    const mockFetch = jest.fn<typeof fetch>(async (input, init) => {
      const url = String(input);
      if (url.includes('/zh/')) {
        return { ok: true, status: 200, json: async () => [{ label: 'smile-zh' }] } as Response;
      }
      if (url.includes('/ja/')) {
        return { ok: true, status: 200, json: async () => [{ label: 'smile-ja' }] } as Response;
      }
      throw new Error('unexpected url');
    });
    globalThis.fetch = mockFetch;

    const zh = await manager.load('emojibase', { params: { locale: 'zh' } });
    const zhCached = await manager.load('emojibase', { params: { locale: 'zh' } });
    const ja = await manager.load('emojibase', { params: { locale: 'ja' } });

    expect(zh).toEqual([{ label: 'smile-zh' }]);
    expect(zhCached).toEqual([{ label: 'smile-zh' }]);
    expect(ja).toEqual([{ label: 'smile-ja' }]);
    expect(mockFetch).toHaveBeenCalledTimes(2);
    expect(mockFetch.mock.calls[0][1]?.integrity).toBe('sha384-data');

    // HTTP 500 triggers fallback to source #2 and retries cleanly after total failure.
    let failAll = true;
    const fallbackFetch = jest.fn<typeof fetch>(async (input) => {
      const url = String(input);
      if (failAll || url.includes('bad.example.com')) {
        return { ok: false, status: 500, json: async () => ({}) } as Response;
      }
      return { ok: true, status: 200, json: async () => ({ recovered: true }) } as Response;
    });
    globalThis.fetch = fallbackFetch;

    await expect(manager.loadJson(['https://bad.example.com/a.json', 'https://good.example.com/a.json'], { id: 'retry-json' })).rejects.toThrow(
      "External JSON 'retry-json' failed to load"
    );

    failAll = false;
    await expect(manager.loadJson(['https://bad.example.com/a.json', 'https://good.example.com/a.json'], { id: 'retry-json' })).resolves.toEqual({
      recovered: true,
    });
  });

  test('supports generic asset URLs, templates, and fetch fallback', async () => {
    manager.hydrate({
      assets: {
        twemoji: {
          id: 'twemoji',
          type: 'asset',
          sources: [
            { url: 'https://mirror.example.cn/gh/jdecked/twemoji@{version}/assets/' },
            { url: 'https://cdn.jsdelivr.net/gh/jdecked/twemoji@{version}/assets/' },
          ],
        },
        sprite: {
          id: 'sprite',
          type: 'asset',
          sources: [{ url: 'https://bad.example.com/sprite.png' }, { url: 'https://good.example.com/sprite.png' }],
        },
      },
    });

    expect(manager.url('twemoji', { version: '15' })).toBe('https://mirror.example.cn/gh/jdecked/twemoji@15/assets/');
    expect(manager.urls('twemoji', { version: '15' })).toEqual([
      'https://mirror.example.cn/gh/jdecked/twemoji@15/assets/',
      'https://cdn.jsdelivr.net/gh/jdecked/twemoji@15/assets/',
    ]);
    await expect(manager.load('twemoji', { params: { version: '15' } })).resolves.toBe('https://mirror.example.cn/gh/jdecked/twemoji@15/assets/');

    const mockFetch = jest.fn<typeof fetch>(async (input) => {
      if (String(input).includes('bad.example.com')) {
        return { ok: false, status: 404 } as Response;
      }
      return { ok: true, status: 200, url: String(input) } as Response;
    });
    globalThis.fetch = mockFetch;

    const res = await manager.fetch('sprite');
    expect(res.url).toBe('https://good.example.com/sprite.png');
  });

  test('supports pluggable custom loaders via registerLoader and Extend.ExternalAssets().loader()', async () => {
    manager.hydrate({
      assets: {
        'my-wasm': {
          id: 'my-wasm',
          type: 'wasm',
          timeout: 3200,
          sources: [{ url: 'https://cdn.example.com/module.wasm' }],
        },
        'missing-mode': {
          id: 'missing-mode',
          type: 'unknown-mode',
          sources: [{ url: 'https://cdn.example.com/file.bin' }],
        },
      },
    });

    const wasmLoader = jest.fn(async ({ id, sources, timeout, manager: mgr }) => ({
      id,
      url: sources[0].url,
      timeout,
      sameManager: mgr === manager,
    }));

    const fakeApp = { externalAssets: manager } as any;
    new ExternalAssetsExtender().loader('wasm', wasmLoader).extend(fakeApp, { name: 'acme-wasm', exports: {} });

    await expect(manager.load('my-wasm')).resolves.toEqual({
      id: 'my-wasm',
      url: 'https://cdn.example.com/module.wasm',
      timeout: 3200,
      sameManager: true,
    });
    expect(wasmLoader).toHaveBeenCalledTimes(1);

    await expect(manager.load('missing-mode')).rejects.toThrow("No loader registered for external asset type 'unknown-mode' (asset 'missing-mode').");
  });

  test('times out and falls back when response.json() stalls after 200 OK headers', async () => {
    jest.useFakeTimers();

    const stalledJsonFetch = jest.fn<typeof fetch>(async (input) => {
      if (String(input).includes('stalled.example.com')) {
        return {
          ok: true,
          status: 200,
          json: () => new Promise(() => {}),
        } as Response;
      }

      return {
        ok: true,
        status: 200,
        json: async () => ({ ok: true }),
      } as Response;
    });
    globalThis.fetch = stalledJsonFetch;

    const promise = manager.loadJson(['https://stalled.example.com/data.json', 'https://fast.example.com/data.json'], {
      id: 'stalled-json',
      timeout: 300,
    });

    await Promise.resolve();
    jest.advanceTimersByTime(300);

    await expect(promise).resolves.toEqual({ ok: true });
    expect(stalledJsonFetch).toHaveBeenCalledTimes(2);
  });
});
