import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from '../../../src/forum/app';
import RequestError from '../../../src/common/utils/RequestError';
import extractText from '../../../src/common/utils/extractText';
import { jest } from '@jest/globals';
import m from 'mithril';
import type Mithril from 'mithril';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

const trans = (key: string) => extractText(app.translator.trans(key));

function makeError(status: number, responseText: string | null = null, url: string = '/api/test'): RequestError {
  return new RequestError(status, responseText, { url, method: 'GET' } as any, { status } as XMLHttpRequest);
}

function catchError(error: RequestError, customErrorHandler?: (e: RequestError) => void): Promise<void> {
  return (app as any).requestErrorCatch(error, customErrorHandler).catch(() => {});
}

function activeAlerts(): { text: string; attrs: Record<string, unknown> }[] {
  return Object.values(app.alerts.getActiveAlerts()).map((state) => ({
    text: extractText(state.children as Mithril.Children),
    attrs: state.attrs as Record<string, unknown>,
  }));
}

function setOnline(value: boolean): void {
  Object.defineProperty(window.navigator, 'onLine', { value, configurable: true });
}

function flushPromises(): Promise<void> {
  // A macrotask runs after all pending promise chains, however deep.
  return new Promise((resolve) => setTimeout(resolve, 0));
}

beforeEach(() => {
  app.alerts.clear();
  (app as any).requestErrorAlert = null;
  (app as any).networkErrorAlert = null;
  (app as any).offlineAlert = null;
  (app as any).deferredRequests = new Map();
  setOnline(true);
});

describe('Application#requestErrorCatch handles network-level failures', () => {
  it('shows a dedicated connection alert for a network-level failure (status 0)', async () => {
    await catchError(makeError(0));

    const alerts = activeAlerts();
    expect(alerts).toHaveLength(1);
    expect(alerts[0].text).toBe(trans('core.lib.error.network_message'));
  });

  it('shows an offline message when the browser reports being offline', async () => {
    setOnline(false);

    await catchError(makeError(0));

    const alerts = activeAlerts();
    expect(alerts).toHaveLength(1);
    expect(alerts[0].text).toBe(trans('core.lib.error.offline_message'));
  });

  it('still shows the cross-origin message for a failed cross-origin request', async () => {
    await catchError(makeError(0, null, 'https://other-origin.example.com/api/test'));

    const alerts = activeAlerts();
    expect(alerts).toHaveLength(1);
    expect(alerts[0].text).toBe(trans('core.lib.error.generic_cross_origin_message'));
  });

  it('prefers the offline message over the cross-origin one while offline', async () => {
    setOnline(false);

    await catchError(makeError(0, null, 'https://other-origin.example.com/api/test'));

    const alerts = activeAlerts();
    expect(alerts).toHaveLength(1);
    expect(alerts[0].text).toBe(trans('core.lib.error.offline_message'));
  });

  it('shows only one alert for multiple network-level failures', async () => {
    await catchError(makeError(0));
    await catchError(makeError(0));
    await catchError(makeError(0));

    expect(activeAlerts()).toHaveLength(1);
  });

  it('rejects with the original RequestError', async () => {
    const error = makeError(0);

    await expect((app as any).requestErrorCatch(error, undefined)).rejects.toBe(error);
  });

  it('respects a custom error handler instead of showing an alert', async () => {
    const customErrorHandler = jest.fn();
    const error = makeError(0);

    await catchError(error, customErrorHandler);

    expect(customErrorHandler).toHaveBeenCalledWith(error);
    expect(activeAlerts()).toHaveLength(0);
    expect(error.alert).not.toBeNull();
  });
});

describe('Application#requestErrorCatch keeps existing behavior for server responses', () => {
  it('shows the generic message for a 500 response', async () => {
    await catchError(makeError(500, 'Internal Server Error'));

    const alerts = activeAlerts();
    expect(alerts).toHaveLength(1);
    expect(alerts[0].text).toBe(trans('core.lib.error.generic_message'));
  });

  it('shows validation error details for a 422 response', async () => {
    const responseText = JSON.stringify({ errors: [{ detail: 'The title is required.' }] });

    await catchError(makeError(422, responseText));

    const alerts = activeAlerts();
    expect(alerts).toHaveLength(1);
    expect(alerts[0].text).toBe('The title is required.');
  });

  it('shows one alert per error for consecutive server errors', async () => {
    await catchError(makeError(500, 'Internal Server Error'));
    await catchError(makeError(500, 'Internal Server Error'));

    expect(activeAlerts()).toHaveLength(2);
  });
});

describe('Application reacts to browser connectivity events', () => {
  it('shows a dismissible offline alert when the browser goes offline', () => {
    window.dispatchEvent(new Event('offline'));

    const alerts = activeAlerts();
    expect(alerts).toHaveLength(1);
    expect(alerts[0].text).toBe(trans('core.lib.error.offline_message'));
    expect(alerts[0].attrs.type).toBe('error');
    expect(alerts[0].attrs.dismissible).toBe(true);
  });

  it('shows only one alert for repeated offline events', () => {
    window.dispatchEvent(new Event('offline'));
    window.dispatchEvent(new Event('offline'));

    expect(activeAlerts()).toHaveLength(1);
  });

  it('replaces a request failure alert with the offline alert when the browser goes offline', async () => {
    await catchError(makeError(0));
    window.dispatchEvent(new Event('offline'));

    const alerts = activeAlerts();
    expect(alerts).toHaveLength(1);
    expect(alerts[0].text).toBe(trans('core.lib.error.offline_message'));
  });

  it('dismisses the offline alert and confirms once the connection is restored', () => {
    jest.useFakeTimers();

    try {
      window.dispatchEvent(new Event('offline'));
      window.dispatchEvent(new Event('online'));

      const alerts = activeAlerts();
      expect(alerts).toHaveLength(1);
      expect(alerts[0].text).toBe(trans('core.lib.connection_restored_message'));

      jest.runAllTimers();

      expect(activeAlerts()).toHaveLength(0);
    } finally {
      jest.useRealTimers();
    }
  });

  it('dismisses a request failure alert once the connection is restored', async () => {
    await catchError(makeError(0));

    jest.useFakeTimers();

    try {
      window.dispatchEvent(new Event('online'));

      jest.runAllTimers();

      expect(activeAlerts()).toHaveLength(0);
    } finally {
      jest.useRealTimers();
    }
  });

  it('does not show a confirmation when the connection was never lost', () => {
    window.dispatchEvent(new Event('online'));

    expect(activeAlerts()).toHaveLength(0);
  });
});

describe('Application defers GET requests that fail while offline', () => {
  let requestSpy: ReturnType<typeof jest.spyOn>;

  beforeEach(() => {
    requestSpy = jest.spyOn(m, 'request');
  });

  afterEach(() => {
    requestSpy.mockRestore();
  });

  it('holds a failed GET request and resolves it once the connection is restored', async () => {
    setOnline(false);
    requestSpy.mockImplementationOnce(() => Promise.reject(makeError(0)));

    const resolved = jest.fn();
    const rejected = jest.fn();
    app.request({ url: '/api/test' }).then(resolved, rejected);

    await flushPromises();

    expect(resolved).not.toHaveBeenCalled();
    expect(rejected).not.toHaveBeenCalled();
    expect(activeAlerts().some((alert) => alert.text === trans('core.lib.error.offline_message'))).toBe(true);

    const response = { data: [] };
    requestSpy.mockImplementationOnce(() => Promise.resolve(response));
    setOnline(true);
    window.dispatchEvent(new Event('online'));

    await flushPromises();

    expect(resolved).toHaveBeenCalledWith(response);
    expect(rejected).not.toHaveBeenCalled();
  });

  it('rejects a non-GET request that fails while offline', async () => {
    setOnline(false);
    requestSpy.mockImplementationOnce(() => Promise.reject(makeError(0)));

    await expect(app.request({ url: '/api/test', method: 'POST' })).rejects.toBeInstanceOf(RequestError);
  });

  it('rejects a GET request that fails at the network level while the browser reports being online', async () => {
    requestSpy.mockImplementationOnce(() => Promise.reject(makeError(0)));

    await expect(app.request({ url: '/api/test' })).rejects.toBeInstanceOf(RequestError);
    expect(activeAlerts().some((alert) => alert.text === trans('core.lib.error.network_message'))).toBe(true);
  });

  it('re-defers a retried GET request that fails while still offline', async () => {
    setOnline(false);
    requestSpy.mockImplementationOnce(() => Promise.reject(makeError(0)));

    const resolved = jest.fn();
    const rejected = jest.fn();
    app.request({ url: '/api/test' }).then(resolved, rejected);

    await flushPromises();

    // The browser briefly reports being online, but the retry fails while
    // offline again: the request must stay deferred, not reject.
    requestSpy.mockImplementationOnce(() => {
      setOnline(false);
      return Promise.reject(makeError(0));
    });
    setOnline(true);
    window.dispatchEvent(new Event('online'));

    await flushPromises();

    expect(resolved).not.toHaveBeenCalled();
    expect(rejected).not.toHaveBeenCalled();

    const response = { data: [] };
    requestSpy.mockImplementationOnce(() => Promise.resolve(response));
    setOnline(true);
    window.dispatchEvent(new Event('online'));

    await flushPromises();

    expect(resolved).toHaveBeenCalledWith(response);
    expect(rejected).not.toHaveBeenCalled();
  });

  it('retries identical deferred requests only once, settling every caller', async () => {
    setOnline(false);
    requestSpy.mockImplementationOnce(() => Promise.reject(makeError(0)));
    requestSpy.mockImplementationOnce(() => Promise.reject(makeError(0)));
    requestSpy.mockImplementationOnce(() => Promise.reject(makeError(0)));

    // A polling extension fires the same request on every tick while offline.
    const resolved = [jest.fn(), jest.fn(), jest.fn()];
    resolved.forEach((callback) => void app.request({ url: '/api/stats', params: { period: 'day' } }).then(callback));

    await flushPromises();

    expect(requestSpy).toHaveBeenCalledTimes(3);

    const response = { data: [] };
    requestSpy.mockImplementationOnce(() => Promise.resolve(response));
    setOnline(true);
    window.dispatchEvent(new Event('online'));

    await flushPromises();

    // One retry for the three identical requests, resolving all callers.
    expect(requestSpy).toHaveBeenCalledTimes(4);
    resolved.forEach((callback) => expect(callback).toHaveBeenCalledWith(response));
  });

  it('retries distinct deferred requests separately', async () => {
    setOnline(false);
    requestSpy.mockImplementationOnce(() => Promise.reject(makeError(0)));
    requestSpy.mockImplementationOnce(() => Promise.reject(makeError(0)));

    const resolvedA = jest.fn();
    const resolvedB = jest.fn();
    app.request({ url: '/api/discussions' }).then(resolvedA);
    app.request({ url: '/api/posts' }).then(resolvedB);

    await flushPromises();

    const responseA = { data: 'discussions' };
    const responseB = { data: 'posts' };
    requestSpy.mockImplementationOnce(() => Promise.resolve(responseA));
    requestSpy.mockImplementationOnce(() => Promise.resolve(responseB));
    setOnline(true);
    window.dispatchEvent(new Event('online'));

    await flushPromises();

    expect(requestSpy).toHaveBeenCalledTimes(4);
    expect(resolvedA).toHaveBeenCalledWith(responseA);
    expect(resolvedB).toHaveBeenCalledWith(responseB);
  });
});

describe('Application#request keeps to the path it was given', () => {
  let sendSpy: ReturnType<typeof jest.spyOn>;

  beforeEach(() => {
    sendSpy = jest.spyOn(XMLHttpRequest.prototype, 'send').mockImplementation(() => {});
  });

  afterEach(() => {
    sendSpy.mockRestore();
  });

  it.each([
    ['a URL', { url: '/api/tags/../../assets/file' }],
    ['an encoded URL', { url: '/api/tags/..%2F..%2Fassets%2Ffile' }],
    ['a URL parameter', { url: '/api/tags/:slug', params: { slug: '../../assets/file' } }],
    ['a request that writes', { method: 'DELETE', url: '/api/tags/../users/1' }],
  ])('answers not found, without sending anything, for a parent segment in %s', async (_, options) => {
    await expect(app.request(options)).rejects.toMatchObject({ status: 404 });

    expect(sendSpy).not.toHaveBeenCalled();
    expect(activeAlerts().map(({ text }) => text)).toEqual([trans('core.lib.error.not_found_message')]);
  });

  it('gives the error to a custom error handler', async () => {
    const errorHandler = jest.fn();

    await expect(app.request({ url: '/api/tags/..%2Fusers', errorHandler })).rejects.toBeInstanceOf(RequestError);

    expect(errorHandler).toHaveBeenCalledWith(expect.objectContaining({ status: 404 }));
    expect(activeAlerts()).toHaveLength(0);
  });

  it('refuses a record ID that leaves the resource', async () => {
    await expect(app.store.find('tags', encodeURIComponent('../../assets/file'))).rejects.toMatchObject({ status: 404 });

    expect(sendSpy).not.toHaveBeenCalled();
  });

  it('returns the promise Mithril tracks for a foreground redraw', () => {
    const promise = Promise.resolve(null);
    const requestSpy = jest.spyOn(m, 'request').mockReturnValue(promise as any);

    expect((app as any).sendRequest({ url: '/api/tags', background: false })).toBe(promise);

    requestSpy.mockRestore();
  });

  it('rejects an invalid URL template', async () => {
    await expect(app.request({ url: '/api/tags/:a:b' })).rejects.toBeInstanceOf(SyntaxError);
  });

  it('sends other requests, whatever their query string holds', () => {
    app.request({ url: '/api/discussions', params: { filter: { q: '../..' } } });

    expect(sendSpy).toHaveBeenCalledTimes(1);
  });
});

describe('Application restores a guest colour scheme for the tab session', () => {
  const setColorScheme = jest.spyOn(app, 'setColorScheme').mockImplementation(() => {});

  beforeEach(() => {
    setColorScheme.mockClear();
    sessionStorage.clear();
    app.session.user = undefined as any;
    app.forum.pushAttributes({ colorScheme: 'auto', allowUserColorScheme: true, disabledColorSchemes: [] });
  });

  test('a scheme stored this session is applied on boot', () => {
    sessionStorage.setItem('colorScheme', 'dark');

    (app as any).initColorScheme();

    expect(setColorScheme).toHaveBeenCalledWith('dark');
  });

  test('with nothing stored, the forum default applies', () => {
    (app as any).initColorScheme();

    expect(setColorScheme).toHaveBeenCalledWith('auto');
  });

  test('a stored choice is ignored when users cannot choose', () => {
    sessionStorage.setItem('colorScheme', 'dark');
    app.forum.pushAttributes({ colorScheme: 'light', allowUserColorScheme: false });

    (app as any).initColorScheme();

    expect(app.allowUserColorScheme).toBe(false);
    expect(app.availableColorSchemes().map(({ id }) => id)).toEqual(['light']);
    expect(setColorScheme).toHaveBeenCalledWith('light');
  });

  test('a stored choice wins over a default other than the system', () => {
    sessionStorage.setItem('colorScheme', 'dark');
    app.forum.pushAttributes({ colorScheme: 'light' });

    (app as any).initColorScheme();

    expect(app.allowUserColorScheme).toBe(true);
    expect(setColorScheme).toHaveBeenCalledWith('dark');
  });

  test('a stored choice that is no longer available gives way to the default', () => {
    sessionStorage.setItem('colorScheme', 'dark');
    app.forum.pushAttributes({ colorScheme: 'light', disabledColorSchemes: ['dark', 'auto'] });

    (app as any).initColorScheme();

    expect(setColorScheme).toHaveBeenCalledWith('light');
    expect(app.availableColorSchemes().map(({ id }) => id)).toEqual(['light', 'light-hc', 'dark-hc']);
  });

  test('there is nothing to choose with a single scheme available', () => {
    app.forum.pushAttributes({ colorScheme: 'light', disabledColorSchemes: ['auto', 'dark', 'light-hc', 'dark-hc'] });

    (app as any).initColorScheme();

    expect(app.allowUserColorScheme).toBe(false);
  });

  test.each([
    ['auto', 'light'],
    ['system', 'auto'],
    ['dark', 'dark'],
  ])('a signed-in user with the preference %s gets %s when the default is light', (preference, expected) => {
    app.session.user = { preferences: () => ({ colorScheme: preference }) } as any;
    app.forum.pushAttributes({ colorScheme: 'light' });

    (app as any).initColorScheme();

    expect(setColorScheme).toHaveBeenCalledWith(expected);
  });
});

describe('Application follows the system colour scheme', () => {
  const matchMedia = window.matchMedia;
  const originalScheme = app.colorScheme;
  let systemDark: boolean;
  let listeners: (() => void)[];

  beforeEach(() => {
    jest.restoreAllMocks();
    systemDark = false;
    listeners = [];
    window.matchMedia = ((query: string) => ({
      matches: query.includes('dark') && systemDark,
      addEventListener: (_: string, callback: () => void) => listeners.push(callback),
    })) as any;
    sessionStorage.clear();
    app.session.user = undefined as any;
  });

  afterAll(() => {
    window.matchMedia = matchMedia;
    app.colorScheme = originalScheme;
  });

  const systemTurnsDark = () => {
    systemDark = true;
    listeners.forEach((listener) => listener());
  };

  test('when users cannot choose', () => {
    app.forum.pushAttributes({ colorScheme: 'auto', allowUserColorScheme: false, disabledColorSchemes: [] });
    (app as any).initColorScheme();
    expect(document.documentElement.getAttribute('data-theme')).toBe('light');

    systemTurnsDark();

    expect(document.documentElement.getAttribute('data-theme')).toBe('dark');
    expect(listeners).toHaveLength(2);
  });

  test('unless another scheme is in use', () => {
    app.forum.pushAttributes({ colorScheme: 'light', allowUserColorScheme: true, disabledColorSchemes: [] });
    (app as any).initColorScheme();

    systemTurnsDark();

    expect(document.documentElement.getAttribute('data-theme')).toBe('light');
  });
});

describe('Application#route puts parameters in the path', () => {
  const slugs = ['c#', 'why?', '100%', '50%25', 'a/b', 'c++', 'a&b', 'me@x:y', 'a:b:c', '标签', '100%标签', 'café', 'plain-slug_1'];

  let prefix: string;
  let basePath: unknown;
  let root: HTMLElement;

  beforeEach(() => {
    prefix = m.route.prefix;
    m.route.prefix = '';
    basePath = app.forum.attribute('basePath');
    app.forum.pushAttributes({ basePath: '' });
    app.routes.thing = { path: '/thing/:slug', component: null as any };
    app.routes.nested = { path: '/thing/:slug/:near', component: null as any };
    root = document.body.appendChild(document.createElement('div'));
  });

  afterEach(() => {
    m.mount(root, null);
    root.remove();
    m.route.prefix = prefix;
    app.forum.pushAttributes({ basePath });
    delete app.routes.thing;
    delete app.routes.nested;
    window.history.replaceState(null, '', '/');
  });

  it.each([
    ['c#', '/thing/c%23'],
    ['why?', '/thing/why%3F'],
    ['100%', '/thing/100%25'],
    ['a/b', '/thing/a%2Fb'],
    ['a:b:c', '/thing/a%3Ab%3Ac'],
  ])('encodes %s', (slug, url) => {
    expect(app.route('thing', { slug })).toBe(url);
  });

  it.each(['plain-slug_1', '标签', "a&b@c+d,e;f=g$h!i'j(k)*l~m.n"])('leaves %s as it is', (slug) => {
    expect(app.route('thing', { slug })).toBe('/thing/' + slug);
  });

  it('encodes each parameter on its own, and leaves the rest to the query string', () => {
    expect(app.route('nested', { slug: 'c#', near: 5, q: 'a#b' })).toBe('/thing/c%23/5?q=a%23b');
  });

  it.each(slugs)('leads the router back to %s, at the same URL', async (slug) => {
    const Page = { view: () => null };
    const url = app.route('thing', { slug });

    m.route(root, '/', { '/': Page, '/thing/:slug': Page });
    m.route.set(url);
    await new Promise((resolve) => setTimeout(resolve, 20));

    expect(m.route.param('slug')).toBe(slug);
    // Links compare their href with this to tell whether they are active.
    expect(m.route.get()).toBe(url);
  });
});
