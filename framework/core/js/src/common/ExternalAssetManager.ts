export type ExternalAssetType = 'script' | 'style' | 'json' | 'asset' | (string & {});

export interface ExternalAssetLoadOptions {
  timeout?: number;
  nonce?: string;
  params?: Record<string, string>;
}

export interface ExternalAssetLoaderContext {
  id: string;
  definition: ExternalAssetDefinition;
  sources: ExternalAssetSource[];
  timeout: number;
  options: ExternalAssetLoadOptions;
  manager: ExternalAssetManager;
}

export type ExternalAssetLoader<T = unknown> = (context: ExternalAssetLoaderContext) => Promise<T>;

export interface ExternalAssetSource {
  url: string;
  integrity?: string;
  crossOrigin?: string;
}

export type ExternalAssetSourceInput = string | ExternalAssetSource;

export interface ExternalAssetDefinition {
  id: string;
  type: ExternalAssetType;
  sources: ExternalAssetSource[];
  global?: string;
  timeout?: number;
  module?: boolean;
}

export interface ExternalAssetsPayload {
  assets?: Record<string, ExternalAssetDefinition>;
  timeout?: number;
}

export interface LoadScriptOptions {
  id?: string;
  global?: string;
  timeout?: number;
  module?: boolean;
  nonce?: string;
  params?: Record<string, string>;
}

export interface LoadStyleOptions {
  id?: string;
  timeout?: number;
  nonce?: string;
  params?: Record<string, string>;
}

export interface LoadJsonOptions {
  id?: string;
  timeout?: number;
  params?: Record<string, string>;
}

export interface FetchAssetOptions {
  id?: string;
  timeout?: number;
  params?: Record<string, string>;
  init?: RequestInit;
}

function assertSafeUrl(url: string): void {
  if (!url || url.trim() !== url || /[\x00-\x1f\x7f]/.test(url)) {
    throw new Error(`Invalid external asset URL: '${url}'.`);
  }

  if (!/^(?:https?:\/\/|\/(?!\/))/i.test(url)) {
    throw new Error(`External asset URL must use http://, https://, or a root-relative path: '${url}'.`);
  }
}

function buildCacheKey(id: string | undefined, prefix: string, primaryUrl: string, params?: Record<string, string>): string {
  const hasParams = params && Object.keys(params).length > 0;
  if (id) {
    return hasParams ? `${id}:${primaryUrl}` : id;
  }

  return `${prefix}:${primaryUrl}`;
}

function interpolateUrl(url: string, params?: Record<string, string>): string {
  if (!params) return url;

  return url.replace(/\{([a-zA-Z0-9_-]+)\}/g, (match, key: string) =>
    Object.prototype.hasOwnProperty.call(params, key) ? encodeURIComponent(params[key]) : match
  );
}

function normalizeSource(input: ExternalAssetSourceInput): ExternalAssetSource {
  if (typeof input === 'string') {
    const url = input.trim();
    assertSafeUrl(url);
    return { url };
  }

  const url = input.url.trim();
  assertSafeUrl(url);

  const source: ExternalAssetSource = { url };
  if (input.integrity) source.integrity = input.integrity;
  if (input.crossOrigin) source.crossOrigin = input.crossOrigin;

  return source;
}

function finalizeSource(source: ExternalAssetSource): ExternalAssetSource {
  if (source.integrity && !source.crossOrigin) {
    return { ...source, crossOrigin: 'anonymous' };
  }

  return source;
}

function deduplicateSources(sources: ExternalAssetSource[]): ExternalAssetSource[] {
  const result: ExternalAssetSource[] = [];
  const seen = new Set<string>();

  for (const source of sources) {
    if (seen.has(source.url)) continue;
    seen.add(source.url);
    result.push(source);
  }

  return result;
}

function resolveGlobal<T>(path?: string): T | undefined {
  if (!path) return undefined;

  let current: any = window;
  for (const segment of path.split('.')) {
    if (current == null || !(segment in current)) return undefined;
    current = current[segment];
  }

  return current as T;
}

/**
 * Loads third-party external scripts, stylesheets, JSON resources, and generic
 * assets with concurrent deduplication, ordered CDN fallbacks, per-source SRI,
 * timeouts, `{param}` URL templates, and overrides.
 */
export default class ExternalAssetManager {
  public static DEFAULT_TIMEOUT_MS = 10_000;

  protected definitions = new Map<string, ExternalAssetDefinition>();
  protected overrides = new Map<string, ExternalAssetSource[]>();

  protected inFlight = new Map<string, Promise<unknown>>();
  protected loaded = new Set<string>();
  protected jsonCache = new Map<string, unknown>();
  protected loaders = new Map<string, ExternalAssetLoader<any>>();

  protected defaultTimeout: number = ExternalAssetManager.DEFAULT_TIMEOUT_MS;

  constructor() {
    this.registerDefaultLoaders();
  }

  /**
   * Register a custom loading mode (e.g. 'wasm', 'font', 'esm') so extensions
   * can extend `app.externalAssets.load()` without modifying core.
   */
  registerLoader<T = unknown>(type: string, loader: ExternalAssetLoader<T>): this {
    if (!/^[a-z][a-z0-9_-]*$/.test(type)) {
      throw new Error(`Invalid external asset loader type: '${type}'.`);
    }

    this.loaders.set(type, loader);

    return this;
  }

  protected registerDefaultLoaders(): void {
    this.registerLoader('asset', ({ sources }) => Promise.resolve(sources[0]?.url ?? null));

    this.registerLoader('json', ({ id, sources, timeout, options }) => {
      const key = buildCacheKey(id, 'json', sources[0]?.url ?? '', options.params);

      return this.trackJsonLoad(key, sources, timeout, id);
    });

    this.registerLoader('style', ({ id, sources, timeout, options }) => {
      const key = buildCacheKey(id, 'style', sources[0]?.url ?? '', options.params);

      return this.trackLoad(key, () => this.loadWithFallback('style', sources, { id, nonce: options.nonce }, timeout));
    });

    this.registerLoader('script', ({ id, definition, sources, timeout, options }) => {
      if (definition.global) {
        const existing = resolveGlobal(definition.global);
        if (existing !== undefined) {
          this.loaded.add(id);
          return Promise.resolve(existing);
        }
      }

      const key = buildCacheKey(id, 'script', sources[0]?.url ?? '', options.params);

      return this.trackLoad(
        key,
        () =>
          this.loadWithFallback('script', sources, { id, global: definition.global, module: definition.module, nonce: options.nonce }, timeout).then(
            () => resolveGlobal(definition.global)
          ),
        () => resolveGlobal(definition.global)
      );
    });
  }

  hydrate(payload?: ExternalAssetsPayload | null): this {
    if (!payload) return this;

    if (typeof payload.timeout === 'number' && payload.timeout > 0) {
      this.defaultTimeout = payload.timeout;
    }

    if (payload.assets) {
      for (const [id, definition] of Object.entries(payload.assets)) {
        this.definitions.set(id, {
          ...definition,
          id,
          sources: definition.sources.map(normalizeSource),
        });
      }
    }

    return this;
  }

  override(id: string, sources: ExternalAssetSourceInput | ExternalAssetSourceInput[]): this {
    const list = (Array.isArray(sources) ? sources : [sources]).map(normalizeSource);
    if (list.length === 0) {
      throw new Error(`External asset override for '${id}' must define at least one source.`);
    }

    this.overrides.set(id, list);

    return this;
  }

  setDefaultTimeout(timeoutMs: number): this {
    if (timeoutMs <= 0) {
      throw new Error('External asset default timeout must be a positive integer.');
    }

    this.defaultTimeout = timeoutMs;

    return this;
  }

  resolveSources(sources: ExternalAssetSourceInput | ExternalAssetSourceInput[], params?: Record<string, string>): ExternalAssetSource[] {
    const initial = (Array.isArray(sources) ? sources : [sources]).map(normalizeSource);

    return deduplicateSources(initial)
      .map((source) => (params ? { ...source, url: interpolateUrl(source.url, params) } : source))
      .map(finalizeSource);
  }

  /**
   * Primary resolved URL for a registered asset (interpolating any `{param}` placeholders).
   */
  url(id: string, params?: Record<string, string>): string | null {
    const all = this.urls(id, params);

    return all.length > 0 ? all[0] : null;
  }

  /**
   * All resolved fallback URLs for a registered asset (interpolating any `{param}` placeholders).
   */
  urls(id: string, params?: Record<string, string>): string[] {
    const sources = this.sourcesForId(id, params);

    return sources ? sources.map((source) => source.url) : [];
  }

  load<T = unknown>(id: string, options: ExternalAssetLoadOptions = {}): Promise<T> {
    const definition = this.definitions.get(id);
    if (!definition) {
      return Promise.reject(new Error(`External asset '${id}' is not registered.`));
    }

    const loader = this.loaders.get(definition.type);
    if (!loader) {
      return Promise.reject(new Error(`No loader registered for external asset type '${definition.type}' (asset '${id}').`));
    }

    const sources = this.sourcesForId(id, options.params) ?? [];
    const timeout = options.timeout ?? definition.timeout ?? this.defaultTimeout;

    return loader({ id, definition, sources, timeout, options, manager: this }) as Promise<T>;
  }

  loadScript<T = unknown>(sources: ExternalAssetSourceInput | ExternalAssetSourceInput[], options: LoadScriptOptions = {}): Promise<T> {
    if (options.global) {
      const existing = resolveGlobal<T>(options.global);
      if (existing !== undefined) {
        this.loaded.add(options.id ?? options.global);
        return Promise.resolve(existing);
      }
    }

    let resolved: ExternalAssetSource[];
    try {
      const jsOverride = options.id ? this.overrides.get(options.id) : undefined;
      resolved = this.resolveSources(jsOverride ?? sources, options.params);
    } catch (error) {
      return Promise.reject(error);
    }

    if (resolved.length === 0) {
      return Promise.reject(new Error('No valid external script sources provided.'));
    }

    const key = buildCacheKey(options.id, 'script', resolved[0].url, options.params);
    const timeout = options.timeout ?? this.defaultTimeout;

    return this.trackLoad<T>(
      key,
      () => this.loadWithFallback('script', resolved, options, timeout).then(() => resolveGlobal<T>(options.global) as T),
      () => resolveGlobal<T>(options.global) as T
    );
  }

  loadStyle(sources: ExternalAssetSourceInput | ExternalAssetSourceInput[], options: LoadStyleOptions = {}): Promise<void> {
    let resolved: ExternalAssetSource[];
    try {
      const jsOverride = options.id ? this.overrides.get(options.id) : undefined;
      resolved = this.resolveSources(jsOverride ?? sources, options.params);
    } catch (error) {
      return Promise.reject(error);
    }

    if (resolved.length === 0) {
      return Promise.reject(new Error('No valid external stylesheet sources provided.'));
    }

    const key = buildCacheKey(options.id, 'style', resolved[0].url, options.params);
    const timeout = options.timeout ?? this.defaultTimeout;

    return this.trackLoad<void>(key, () => this.loadWithFallback('style', resolved, options, timeout));
  }

  loadJson<T = unknown>(sources: ExternalAssetSourceInput | ExternalAssetSourceInput[], options: LoadJsonOptions = {}): Promise<T> {
    let resolved: ExternalAssetSource[];
    try {
      const jsOverride = options.id ? this.overrides.get(options.id) : undefined;
      resolved = this.resolveSources(jsOverride ?? sources, options.params);
    } catch (error) {
      return Promise.reject(error);
    }

    if (resolved.length === 0) {
      return Promise.reject(new Error('No valid external JSON sources provided.'));
    }

    const key = buildCacheKey(options.id, 'json', resolved[0].url, options.params);
    const timeout = options.timeout ?? this.defaultTimeout;

    return this.trackJsonLoad<T>(key, resolved, timeout, options.id);
  }

  fetch(idOrSources: string | ExternalAssetSourceInput | ExternalAssetSourceInput[], options: FetchAssetOptions = {}): Promise<Response> {
    let resolved: ExternalAssetSource[] | null;
    let labelId = options.id;

    try {
      if (typeof idOrSources === 'string' && this.definitions.has(idOrSources)) {
        labelId = idOrSources;
        resolved = this.sourcesForId(idOrSources, options.params);
      } else {
        const jsOverride = options.id ? this.overrides.get(options.id) : undefined;
        resolved = this.resolveSources(jsOverride ?? idOrSources, options.params);
      }
    } catch (error) {
      return Promise.reject(error);
    }

    if (!resolved || resolved.length === 0) {
      return Promise.reject(new Error('No valid external asset sources provided.'));
    }

    const timeout = options.timeout ?? (labelId ? this.definitions.get(labelId)?.timeout : undefined) ?? this.defaultTimeout;

    return this.fetchWithFallback(resolved, timeout, options.init, labelId);
  }

  protected sourcesForId(id: string, params?: Record<string, string>): ExternalAssetSource[] | null {
    const jsOverride = this.overrides.get(id);
    if (jsOverride) {
      return this.resolveSources(jsOverride, params);
    }

    const definition = this.definitions.get(id);
    if (!definition) {
      return null;
    }

    // Server-hydrated definition sources already have PHP overrides applied.
    return definition.sources.map((source) => (params ? { ...source, url: interpolateUrl(source.url, params) } : source)).map(finalizeSource);
  }

  protected trackJsonLoad<T>(key: string, sources: ExternalAssetSource[], timeoutMs: number, id?: string): Promise<T> {
    if (this.jsonCache.has(key)) {
      return Promise.resolve(this.jsonCache.get(key) as T);
    }

    const existing = this.inFlight.get(key);
    if (existing) {
      return existing as Promise<T>;
    }

    const promise = this.fetchJsonWithFallback<T>(sources, timeoutMs, id).then(
      (data) => {
        this.inFlight.delete(key);
        this.jsonCache.set(key, data);
        this.loaded.add(key);
        return data;
      },
      (error) => {
        this.inFlight.delete(key);
        throw error;
      }
    );

    this.inFlight.set(key, promise);

    return promise;
  }

  protected async fetchJsonWithFallback<T>(sources: ExternalAssetSource[], timeoutMs: number, id?: string): Promise<T> {
    const attempted: string[] = [];

    for (const source of sources) {
      attempted.push(source.url);

      try {
        return await this.performFetch<T>(source, timeoutMs, undefined, (response) => response.json() as Promise<T>);
      } catch {
        continue;
      }
    }

    const label = id ? `External JSON '${id}'` : 'External JSON';
    throw new Error(`${label} failed to load from all sources: ${attempted.join(', ')}`);
  }

  protected async fetchWithFallback(sources: ExternalAssetSource[], timeoutMs: number, init?: RequestInit, id?: string): Promise<Response> {
    const attempted: string[] = [];

    for (const source of sources) {
      attempted.push(source.url);

      try {
        return await this.performFetch(source, timeoutMs, init);
      } catch {
        continue;
      }
    }

    const label = id ? `External asset '${id}'` : 'External asset';
    throw new Error(`${label} failed to fetch from all sources: ${attempted.join(', ')}`);
  }

  protected async performFetch<T = Response>(
    source: ExternalAssetSource,
    timeoutMs: number,
    init?: RequestInit,
    parse?: (response: Response) => Promise<T>
  ): Promise<T> {
    const controller = typeof AbortController !== 'undefined' ? new AbortController() : undefined;
    let timer: ReturnType<typeof setTimeout> | undefined;

    const timeoutPromise = new Promise<never>((_, reject) => {
      timer = setTimeout(() => {
        controller?.abort();
        reject(new Error(`Timed out fetching ${source.url}`));
      }, timeoutMs);
    });

    const requestInit: RequestInit = {
      ...init,
      ...(controller ? { signal: controller.signal } : {}),
      ...(source.integrity ? { integrity: source.integrity } : {}),
    };

    const run = async (): Promise<T> => {
      const response = await fetch(source.url, requestInit);
      if (!response.ok) {
        throw new Error(`HTTP ${response.status} loading ${source.url}`);
      }
      return parse ? await parse(response) : (response as unknown as T);
    };

    try {
      return await Promise.race([run(), timeoutPromise]);
    } finally {
      if (timer !== undefined) clearTimeout(timer);
    }
  }

  protected trackLoad<T>(key: string, start: () => Promise<T>, onLoaded?: () => T): Promise<T> {
    if (this.loaded.has(key)) {
      return Promise.resolve(onLoaded ? onLoaded() : (undefined as T));
    }

    const existing = this.inFlight.get(key);
    if (existing) {
      return existing as Promise<T>;
    }

    const promise = start().then(
      (result) => {
        this.inFlight.delete(key);
        this.loaded.add(key);
        return result;
      },
      (error) => {
        this.inFlight.delete(key);
        throw error;
      }
    );

    this.inFlight.set(key, promise);

    return promise;
  }

  protected async loadWithFallback(
    type: 'script' | 'style',
    sources: ExternalAssetSource[],
    options: { id?: string; global?: string; module?: boolean; nonce?: string },
    timeoutMs: number
  ): Promise<void> {
    const existing = this.findExisting(type, options.id, sources);
    if (existing) {
      if (type === 'style' && (existing as HTMLLinkElement).sheet) {
        return;
      }
      if (existing.dataset.flarumAssetLoaded === 'true') {
        if (type !== 'script' || !options.global || resolveGlobal(options.global) !== undefined) {
          return;
        }
        existing.remove();
      } else {
        try {
          await this.waitForElement(existing, type, timeoutMs);
          if (type === 'script' && options.global && resolveGlobal(options.global) === undefined) {
            throw new Error(`External script '${options.id ?? existing.getAttribute('src')}' loaded without defining global '${options.global}'.`);
          }
          return;
        } catch {
          const attr = type === 'script' ? 'src' : 'href';
          const failedUrl = existing.getAttribute(attr);
          existing.remove();
          sources = sources.filter((source) => source.url !== failedUrl);
        }
      }
    }

    const attempted: string[] = [];

    for (const source of sources) {
      attempted.push(source.url);

      try {
        const element = await this.injectElement(type, source, options, timeoutMs);
        if (type === 'script' && options.global && resolveGlobal(options.global) === undefined) {
          element.remove();
          throw new Error(`External script '${options.id ?? source.url}' loaded without defining global '${options.global}'.`);
        }
        return;
      } catch {
        continue;
      }
    }

    const noun = type === 'script' ? 'script' : 'stylesheet';
    const label = options.id ? `External ${noun} '${options.id}'` : `External ${noun}`;
    throw new Error(`${label} failed to load from all sources: ${attempted.join(', ')}`);
  }

  protected injectElement(
    type: 'script' | 'style',
    source: ExternalAssetSource,
    options: { id?: string; module?: boolean; nonce?: string },
    timeoutMs: number
  ): Promise<HTMLElement> {
    return new Promise((resolve, reject) => {
      const element = type === 'script' ? document.createElement('script') : document.createElement('link');

      if (type === 'script') {
        const script = element as HTMLScriptElement;
        script.src = source.url;
        script.async = true;
        if (options.module) script.type = 'module';
      } else {
        const link = element as HTMLLinkElement;
        link.rel = 'stylesheet';
        link.href = source.url;
      }

      if (options.id) element.setAttribute('data-flarum-asset-id', options.id);
      if (source.integrity) element.integrity = source.integrity;
      if (source.crossOrigin) element.crossOrigin = source.crossOrigin;
      if (options.nonce) element.nonce = options.nonce;

      let settled = false;
      const cleanup = () => {
        clearTimeout(timer);
        element.onload = null;
        element.onerror = null;
      };

      const timer = setTimeout(() => {
        if (settled) return;
        settled = true;
        cleanup();
        element.remove();
        reject(new Error(`Timed out loading ${type}: ${source.url}`));
      }, timeoutMs);

      element.onload = () => {
        if (settled) return;
        settled = true;
        cleanup();
        element.dataset.flarumAssetLoaded = 'true';
        resolve(element);
      };

      element.onerror = () => {
        if (settled) return;
        settled = true;
        cleanup();
        element.remove();
        reject(new Error(`Failed to load ${type}: ${source.url}`));
      };

      document.head.appendChild(element);
    });
  }

  protected findExisting(type: 'script' | 'style', id: string | undefined, sources: ExternalAssetSource[]): HTMLElement | null {
    const urls = new Set(sources.map((source) => source.url));
    const selector = type === 'script' ? 'script' : 'link[rel~="stylesheet"]';
    const attr = type === 'script' ? 'src' : 'href';

    for (const element of Array.from(document.querySelectorAll<HTMLElement>(selector))) {
      if (id && element.getAttribute('data-flarum-asset-id') === id) {
        return element;
      }
      const value = element.getAttribute(attr);
      if (value && urls.has(value)) {
        return element;
      }
    }

    return null;
  }

  protected waitForElement(element: HTMLElement, type: 'script' | 'style', timeoutMs: number): Promise<void> {
    return new Promise((resolve, reject) => {
      let settled = false;
      const cleanup = () => {
        clearTimeout(timer);
        element.removeEventListener('load', onLoad);
        element.removeEventListener('error', onError);
      };

      const onLoad = () => {
        if (settled) return;
        settled = true;
        cleanup();
        element.dataset.flarumAssetLoaded = 'true';
        resolve();
      };

      const onError = () => {
        if (settled) return;
        settled = true;
        cleanup();
        reject(new Error(`Existing external ${type} failed to load.`));
      };

      const timer = setTimeout(() => {
        if (settled) return;
        settled = true;
        cleanup();
        reject(new Error(`Timed out waiting for existing external ${type}.`));
      }, timeoutMs);

      element.addEventListener('load', onLoad);
      element.addEventListener('error', onError);
    });
  }
}
