import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { app } from 'flarum/admin';
import { extend } from 'flarum/common/extend';
import Component from 'flarum/common/Component';
import PageState from 'flarum/common/states/PageState';
import ItemList from 'flarum/common/utils/ItemList';
import mq from 'mithril-query';
import flatten from 'flat';
import jsYaml from 'js-yaml';
import fs from 'fs';
import path from 'path';
import { jest } from '@jest/globals';
import Alert from 'flarum/common/components/Alert';
import alertControls from '../../../src/admin/alertControls';
import keyedItems from '../../../src/admin/keyedItems';
import DiscoverTab from '../../../src/admin/components/DiscoverTab';
import ExtensionManagerPage from '../../../src/admin/components/ExtensionManagerPage';
import InstalledTab from '../../../src/admin/components/InstalledTab';
import LazyComponent from '../../../src/admin/components/LazyComponent';
import RunPanel from '../../../src/admin/components/RunPanel';
import removeWithExtensionManager from '../../../src/admin/removeWithExtensionManager';

let requests: any[] = [];
let shown: any[] = [];

const flush = () => new Promise((r) => setTimeout(r, 0));

beforeAll(() => {
  bootstrapAdmin();
  app.boot();

  const locale = path.resolve(process.cwd(), '../locale/en.yml');
  app.translator.addTranslations(flatten(jsYaml.load(fs.readFileSync(locale, 'utf8')) as object));
});

beforeEach(() => {
  requests = [];
  shown = [];
  (app as any).request = (options: any) => {
    requests.push(options);
    return new Promise(() => {});
  };
  (app.alerts as any).show = (...args: any[]) => shown.push(args);
  // What a chunk that can't be loaded logs.
  jest.spyOn(console, 'error').mockImplementation(() => {});
});

afterEach(() => jest.restoreAllMocks());

const run = (over: Record<string, unknown> = {}): any => ({
  id: 'r1',
  state: 'running',
  phase: 'apply',
  items: ['acme/one'],
  index: 0,
  log: ['one line'],
  packages: ['acme/one'],
  mode: 'update',
  ...over,
});

const panelAttrs = (over: Record<string, unknown> = {}): any => ({
  run: run(),
  driver: null,
  busy: false,
  stale: false,
  rollbackNote: null,
  onprogress: () => {},
  ondone: () => {},
  onrollback: () => {},
  ondismiss: () => {},
  ...over,
});

class Greeting extends Component<{ name: string }> {
  view() {
    return m('p.Greeting', 'Hello ' + this.attrs.name);
  }
}

describe('a component in a chunk of its own', () => {
  test('shows a spinner until it arrives, then itself, and no spinner the next time', async () => {
    const load = jest.fn(() => Promise.resolve({ default: Greeting }));
    const out = mq({ view: () => LazyComponent.of(load, { name: 'Ada' }) });

    out.should.have('.LoadingIndicator');

    await flush();
    out.redraw();
    out.should.not.have('.LoadingIndicator');
    expect(out.first('.Greeting').textContent).toBe('Hello Ada');

    mq(LazyComponent, { load, componentAttrs: { name: 'Bo' } }).should.have('.Greeting');
    expect(load).toHaveBeenCalledTimes(1);
  });

  test('says when it could not be loaded, and loads on a second try', async () => {
    let online = false;
    const load = () => (online ? Promise.resolve({ default: Greeting }) : Promise.reject(new Error('Loading chunk failed')));
    const out = mq({ view: () => LazyComponent.of(load, { name: 'Ada' }) });

    await flush();
    out.redraw();
    out.should.not.have('.LoadingIndicator');
    expect(out.first('.Alert--error').getAttribute('role')).toBe('alert');

    online = true;
    out.click('.Button');
    await flush();
    out.redraw();
    out.should.not.have('.Alert--error');
    out.should.have('.Greeting');
  });
});

describe('a chunk that did not arrive', () => {
  afterEach(() => jest.useRealTimers());

  const broken = () => {
    const load: any = jest.fn(() => (load.works ? Promise.resolve({ default: Greeting }) : Promise.reject(new Error('Loading chunk failed'))));
    return load;
  };

  test('is asked for again by itself, less and less often, and keeps saying it failed meanwhile', async () => {
    jest.useFakeTimers();
    const load = broken();
    const out = mq({ view: () => LazyComponent.of(load, { name: 'Ada' }) });

    await jest.advanceTimersByTimeAsync(0);
    expect(load).toHaveBeenCalledTimes(1);
    await jest.advanceTimersByTimeAsync(2000);
    expect(load).toHaveBeenCalledTimes(2);
    out.redraw();
    out.should.have('.Alert--error');
    await jest.advanceTimersByTimeAsync(2000);
    expect(load).toHaveBeenCalledTimes(2);

    load.works = true;
    await jest.advanceTimersByTimeAsync(2000);
    out.redraw();
    out.should.have('.Greeting');
    await jest.advanceTimersByTimeAsync(120000);
    expect(load).toHaveBeenCalledTimes(3);
  });

  test('is not asked for again once its place on the page is gone', async () => {
    jest.useFakeTimers();
    const [before, during] = [broken(), broken()];
    const root = document.createElement('div');

    m.render(root, LazyComponent.of(before, { name: 'Ada' }) as any);
    await jest.advanceTimersByTimeAsync(0);
    m.render(root, []);
    m.render(root, LazyComponent.of(during, { name: 'Ada' }) as any);
    m.render(root, []);
    await jest.advanceTimersByTimeAsync(120000);

    expect(before).toHaveBeenCalledTimes(1);
    expect(during).toHaveBeenCalledTimes(1);
  });
});

describe('starting a run', () => {
  const failing = () => jest.spyOn(LazyComponent, 'fetch').mockImplementation(() => Promise.reject(new Error('Loading chunk failed')));
  const settle = async () => {
    for (let i = 0; i < 5; i++) await flush();
  };

  test('is not asked for when the panel that would drive it cannot be loaded', async () => {
    failing();
    const page: any = new (ExtensionManagerPage as any)();

    page.start(['acme/one']);
    expect(page.starting).toBe(true);
    await settle();

    expect(requests).toEqual([]);
    expect(page.starting).toBe(false);
    expect(shown).toHaveLength(1);
  });

  test('but an undo from History is: the server does all of it in that request', async () => {
    failing();
    const page: any = new (ExtensionManagerPage as any)();
    page.run = run({ state: 'done' });
    page.dismissed = true;
    (app as any).confirm = () => Promise.resolve(true);

    page.rollBackFromHistory();
    await settle();

    expect(requests.map(({ url }) => url)).toEqual([expect.stringContaining('/extension-manager/rollback')]);
    expect(shown).toEqual([]);
  });

  test('nor is a removal from another extension’s own page', async () => {
    failing();

    removeWithExtensionManager({ name: 'acme/foo' } as any);
    await settle();

    expect(requests).toEqual([]);
    expect(shown).toHaveLength(1);
  });

  test('a removal opens the page that shows its progress', async () => {
    jest.spyOn(LazyComponent, 'fetch').mockResolvedValue(undefined);
    const go = jest.spyOn(m.route, 'set').mockImplementation(() => {});
    (app as any).request = (options: any) => {
      requests.push(options);
      return Promise.resolve({});
    };

    removeWithExtensionManager({ name: 'acme/foo' } as any);
    await settle();

    expect(requests.map(({ body }) => body)).toEqual([{ packages: ['acme/foo'], mode: 'remove' }]);
    expect(go).toHaveBeenCalledTimes(1);
  });

  test('a removal is dropped when its page was left while the panel loaded', async () => {
    let arrive: () => void = () => {};
    jest.spyOn(LazyComponent, 'fetch').mockImplementation(() => new Promise<void>((resolve) => (arrive = resolve)));
    const go = jest.spyOn(m.route, 'set').mockImplementation(() => {});

    removeWithExtensionManager({ name: 'acme/foo' } as any);
    app.current = new PageState(null);
    arrive();
    await settle();

    expect(requests).toEqual([]);
    expect(go).not.toHaveBeenCalled();
    expect(shown).toEqual([]);
  });

  describe('without a connection', () => {
    const connection = (online: boolean) => jest.spyOn(navigator, 'onLine', 'get').mockReturnValue(online);
    // Core answers an import() that failed offline once the browser is online again.
    const held = () => jest.spyOn(LazyComponent, 'fetch').mockImplementation(() => new Promise(() => {}));

    test('fails at once, rather than going ahead when it is back', async () => {
      held();
      connection(false);
      const page: any = new (ExtensionManagerPage as any)();

      page.start(['acme/one']);
      await settle();

      expect(requests).toEqual([]);
      expect(page.starting).toBe(false);
      // Core's alert, from when the connection went, is still up.
      expect(shown).toEqual([]);
    });

    test('and so it does when the connection goes while the panel loads', async () => {
      held();
      connection(true);
      const page: any = new (ExtensionManagerPage as any)();

      page.start(['acme/one']);
      await settle();
      expect(page.starting).toBe(true);

      connection(false);
      window.dispatchEvent(new Event('offline'));
      await settle();

      expect(requests).toEqual([]);
      expect(page.starting).toBe(false);
      // Core's own.
      expect(shown).toHaveLength(1);
    });
  });

  test('nor is one whose page was left while the panel loaded', async () => {
    let arrive: () => void = () => {};
    jest.spyOn(LazyComponent, 'fetch').mockImplementation(() => new Promise<void>((resolve) => (arrive = resolve)));
    const page: any = new (ExtensionManagerPage as any)();

    page.start(['acme/one']);
    page.onremove({});
    arrive();
    await settle();

    expect(requests).toEqual([]);
    expect(shown).toEqual([]);
  });

  test('shows the panel where an earlier one could not be loaded', async () => {
    let online = false;
    const load = () => (online ? Promise.resolve({ default: Greeting }) : Promise.reject(new Error('Loading chunk failed')));
    const out = mq({ view: () => LazyComponent.of(load, { name: 'Ada' }) });
    await flush();
    out.redraw();
    out.should.have('.Alert--error');

    online = true;
    await LazyComponent.fetch(load);
    out.redraw();
    out.should.have('.Greeting');
  });
});

describe('the page’s tabs', () => {
  const page = (): any => {
    const page: any = new (ExtensionManagerPage as any)();
    page.host = { checks: [], summary: 'All good' };
    return page;
  };

  test.each([
    ['discover', '.ExtensionManager-discover'],
    ['installed', '.ExtensionManager-checkline'],
    ['history', '.Placeholder'],
    ['sources', '.ExtensionManager-src'],
    ['host', '.ExtensionManager-host'],
  ])('%s is loaded and drawn', async (tab, selector) => {
    (app as any).request = () => Promise.resolve({ repositories: [], stability: { minimumStability: 'stable', preferStable: true }, auth: { stored: [] }, note: '' });
    const manager = page();
    const root = document.createElement('div');
    const draw = () => m.render(root, manager.pageTabContent(tab, {}));

    draw();
    for (let i = 0; i < 200 && !root.querySelector(selector); i++) {
      await new Promise((r) => setTimeout(r, 5));
      draw();
    }
    draw();

    expect(root.querySelector('.Alert--error')).toBeNull();
    expect(root.querySelector(selector)).not.toBeNull();
  });

  test.each(['nonsense', 'constructor', '__proto__', { toString: 'installed' }, ['installed']])('?tab=%j is ignored', (tab) => {
    const fetch = jest.spyOn(LazyComponent, 'fetch').mockResolvedValue(undefined);

    page().preloadTab(tab);
    expect(fetch).not.toHaveBeenCalled();

    page().preloadTab('installed');
    expect(fetch).toHaveBeenCalledTimes(1);
  });
});

describe('what other extensions can change', () => {
  const buttons = (root: Element) => Array.from(root.querySelectorAll('.ExtensionManager-runActions .Button')).map((b) => b.textContent);

  test('a finished run’s buttons', () => {
    const original = RunPanel.prototype.actionItems;

    extend(RunPanel.prototype, 'actionItems', (items: ItemList<any>) => {
      items.remove('reload');
      items.add('acme', m('button.Button', 'Acme'), 15);
    });

    const out = mq(RunPanel, panelAttrs({ run: run({ state: 'done' }) }));
    RunPanel.prototype.actionItems = original;

    expect(buttons(out.rootEl)).toEqual(['Dismiss', 'Acme', 'Undo this update']);
  });

  test('an extension’s card, which is passed along', () => {
    const original = InstalledTab.prototype.cardTagItems;

    extend(InstalledTab.prototype, 'cardTagItems', (items: ItemList<any>, extension: any) => {
      items.add('acme', m('span.Acme', extension.package));
    });

    const root = document.createElement('div');
    const tab = Object.create(InstalledTab.prototype);
    tab.attrs = { starting: false };
    m.render(root, tab.card({ id: 'acme-foo', name: 'Foo', package: 'acme/foo', icon: null, enabled: true }));
    InstalledTab.prototype.cardTagItems = original;

    expect(root.querySelector('.ExtensionManager-tags')!.textContent).toBe('enabledacme/foo');
  });
});

describe('an alert’s controls', () => {
  test('are list items of their own, beside its dismiss button, and may have a key', () => {
    const items = new ItemList<any>();
    items.add('open', m('button', 'Open'), 10).add('acme', m('button', { key: 'mine' }, 'Acme'));

    const out = mq(Alert, { type: 'info', controls: alertControls(items) });

    expect(Array.from(out.rootEl.querySelectorAll('.Alert-controls > li')).map((li: any) => li.textContent)).toEqual(['Open', 'Acme', '']);
  });
});

describe('a category', () => {
  test('keeps its button, and so the focus, when another comes before it', () => {
    const original = DiscoverTab.prototype.categoryItems;
    const root = document.createElement('div');
    const tab = Object.create(DiscoverTab.prototype);
    tab.category = '';

    m.render(root, tab.categories());
    const themes = Array.from(root.querySelectorAll('button')).find((b) => b.textContent === 'Themes');
    extend(DiscoverTab.prototype, 'categoryItems', (items: ItemList<any>) => {
      items.add('acme', { id: 'acme', label: 'Acme' }, 35);
    });
    m.render(root, tab.categories());
    DiscoverTab.prototype.categoryItems = original;

    expect(themes).toBeDefined();
    expect(Array.from(root.querySelectorAll('button')).find((b) => b.textContent === 'Themes')).toBe(themes);
  });

  test('is encoded in the search it narrows', () => {
    const tab: any = new (DiscoverTab as any)();
    tab.category = 'a&b';
    tab.search();

    expect(requests[0].url).toContain('&category=a%26b');
  });
});

describe('items that come and go', () => {
  test('a card’s button is never handed to another action, and may have a key', () => {
    const original = InstalledTab.prototype.cardActionItems;
    extend(InstalledTab.prototype, 'cardActionItems', (items: ItemList<any>) => {
      items.add('acme', m('button.Acme', { key: 'mine' }));
    });

    const root = document.createElement('div');
    const tab = Object.create(InstalledTab.prototype);
    tab.attrs = { starting: false };
    const card = { id: 'acme-foo', name: 'Foo', package: 'acme/foo', icon: null, enabled: false };

    m.render(root, tab.card(card));
    const [remove, acme] = Array.from(root.querySelectorAll('.ExtensionManager-actions button'));
    expect(remove.textContent).toBe('Remove');

    m.render(root, tab.card({ ...card, update: { from: '1.0.0', to: '1.1.0' } }));
    InstalledTab.prototype.cardActionItems = original;

    expect(root.contains(remove)).toBe(false);
    expect(root.querySelector('.Acme')).toBe(acme);
  });

  test('leave the ones around them as they were', () => {
    const root = document.createElement('div');
    const list = (names: string[]) => {
      const items = new ItemList<any>();
      names.forEach((name) => items.add(name, m('p', { className: name })));
      return keyedItems(items);
    };

    m.render(root, list(['notice', 'log']));
    const log = root.querySelector('.log');

    m.render(root, list(['log']));
    expect(root.querySelector('.log')).toBe(log);
  });

  test('are put in order of priority, and may be text or nothing', () => {
    const root = document.createElement('div');
    const items = new ItemList<any>();
    items.add('last', 'b', -5).add('none', null).add('first', 'a', 5);

    m.render(root, keyedItems(items) as any);
    expect(root.textContent).toBe('ab');
  });

  test('the log keeps its element, and so its scroll position, as a run ends', () => {
    const root = document.createElement('div');
    document.body.append(root);
    let attrs = panelAttrs({ busy: true, stale: true });
    m.mount(root, { view: () => m(RunPanel, attrs) });
    const log = root.querySelector('.ExtensionManager-log');

    attrs = panelAttrs({ run: run({ state: 'done' }) });
    m.redraw.sync();

    expect(log).not.toBeNull();
    expect(root.querySelector('.ExtensionManager-log')).toBe(log);
    m.mount(root, null);
  });
});
