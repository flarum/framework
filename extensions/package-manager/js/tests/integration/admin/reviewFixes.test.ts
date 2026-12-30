import bootstrapAdmin from '@flarum/jest-config/src/bootstrap/admin';
import { app } from 'flarum/admin';
import m from 'mithril';
import mq from 'mithril-query';
import flatten from 'flat';
import jsYaml from 'js-yaml';
import fs from 'fs';
import path from 'path';
import dayjs from 'dayjs';
import CorePanel from '../../../src/admin/components/CorePanel';
import RunPanel from '../../../src/admin/components/RunPanel';
import DiscoverTab from '../../../src/admin/components/DiscoverTab';
import HistoryTab from '../../../src/admin/components/HistoryTab';
import ExtensionManagerPage from '../../../src/admin/components/ExtensionManagerPage';
import InstalledTab from '../../../src/admin/components/InstalledTab';
import type { CoreRow } from '../../../src/admin/types';
import { alertOnce } from '../../../src/admin/errors';
import { reloadAfter } from '../../../src/admin/runState';

/*
 * The fixes from flarum/framework#5357's frontend findings, each driven the
 * way the browser would: real components, core's app, and a request stub that
 * answers when the test says so.
 */

type Call = { opts: any; resolve: (v: any) => void; reject: (e: any) => void };
let calls: Call[] = [];
let shown: any[] = [];
let modals: any[] = [];
let dismissed: any[] = [];

/** A translated message as plain text: the translator returns an array when it has placeholders. */
const text = (v: any): string => (Array.isArray(v) ? v.flat(Infinity).join('') : String(v));

const flush = () => new Promise((r) => setTimeout(r, 0));

const waitFor = async (condition: () => unknown) => {
  for (let i = 0; i < 200 && !condition(); i++) await new Promise((r) => setTimeout(r, 5));
};

beforeAll(() => {
  bootstrapAdmin();
  // Core's admin bundle provides this global; HistoryTab uses it.
  (globalThis as any).dayjs = dayjs;
  app.boot();

  const locale = path.resolve(process.cwd(), '../locale/en.yml');
  app.translator.addTranslations(flatten(jsYaml.load(fs.readFileSync(locale, 'utf8')) as object));
});

beforeEach(() => {
  calls = [];
  shown = [];
  modals = [];
  dismissed = [];

  (app as any).request = (opts: any) =>
    new Promise((resolve, reject) => {
      calls.push({
        opts,
        resolve,
        // Core runs the request's errorHandler before rejecting; so does this.
        reject: (e: any) => {
          if (opts.errorHandler) opts.errorHandler(e);
          reject(e);
        },
      });
    });
  (app.alerts as any).show = (...args: any[]) => {
    shown.push(args);
    return shown.length;
  };
  (app.alerts as any).dismiss = (key: any) => dismissed.push(key);
  (app.modal as any).show = (component: any, attrs: any) => {
    modals.push(attrs);
    return Promise.resolve();
  };
});

function run(over: Record<string, unknown> = {}) {
  return {
    id: 'r1',
    state: 'running',
    phase: 'apply',
    items: ['acme/one'],
    index: 0,
    log: [],
    error: null,
    errorStep: null,
    packages: ['acme/one'],
    mode: 'update',
    migrations: [],
    ...over,
  };
}

describe('the core Update button', () => {
  test('waits for the pre-flight, then asks before starting', async () => {
    const begun: string[][] = [];
    const out = mq(CorePanel, { starting: false, checkedAt: 1, onbegin: (p: string[]) => begun.push(p), onnightly: () => {} });

    calls[0].resolve({ current: '2.0.0', newest: { from: '2.0.0', to: '2.1.0', conflict: {} }, preflight: null });
    await flush();
    out.redraw();

    // The pre-flight has not answered: nothing is blocked only because nothing is checked.
    expect(out.find('.ExtensionManager-coreHead .Button--primary')[0].disabled).toBe(true);
    out.should.contain(app.translator.trans('flarum-extension-manager.admin.updater.core.preflight', { version: '2.1.0' }, true));

    calls[1].resolve({
      preflight: {
        target: '2.1.0',
        verdicts: [{ package: 'acme/one', installed: '1.0.0', state: 'needs-update', requires: null, to: '1.1.0' }],
        pending: [],
        blocked: 0,
        updating: 1,
      },
    });
    await flush();
    out.redraw();

    const button = out.find('.ExtensionManager-coreHead .Button--primary')[0];
    expect(button.disabled).toBe(false);

    button.click();

    expect(begun).toEqual([]);
    expect(modals).toHaveLength(1);
    expect(text(modals[0].title)).toBe('Update Flarum to 2.1.0?');
    expect(text(modals[0].message)).toContain('This forum runs Flarum 2.0.0 now. 1 extension listed below is updated with it');

    modals[0].onanswer(true);
    await flush();
    expect(begun).toEqual([['flarum/core', 'acme/one']]);
  });

  test('stays disabled when the pre-flight fails to load', async () => {
    const out = mq(CorePanel, { starting: false, checkedAt: 1, onbegin: () => {}, onnightly: () => {} });

    calls[0].resolve({ current: '2.0.0', newest: { from: '2.0.0', to: '2.1.0', conflict: {} }, preflight: null });
    await flush();
    calls[1].reject({ status: 500 });
    await flush();
    out.redraw();

    expect(out.find('.ExtensionManager-coreHead .Button--primary')[0].disabled).toBe(true);
  });

  /** The panel after the server's pre-flight has answered with one extension the newer Flarum refuses. */
  const refusing = async (
    row: Pick<CoreRow, 'state'> & Partial<CoreRow>,
    onbegin: (p: string[]) => void = () => {},
    repin = false,
    others: CoreRow[] = []
  ) => {
    const out = mq(CorePanel, { starting: false, checkedAt: 1, onbegin, onnightly: () => {} });
    const verdict: CoreRow = { package: 'flarum/tags', installed: 'v2.1.1', requires: '^2.1.1', to: null, refused: '<2.1.2', held: null, ...row };

    calls[0].resolve({ current: '2.1.1', newest: { from: 'v2.1.1', to: 'v2.1.2', conflict: { 'flarum/tags': '<2.1.2' } }, preflight: null });
    await flush();
    calls[1].resolve({
      preflight: {
        target: 'v2.1.2',
        verdicts: [verdict, ...others],
        pending: [],
        blocked: verdict.state === 'blocked' ? 1 : 0,
        updating: verdict.state === 'needs-update' ? 1 : 0,
        repin,
      },
    });
    await flush();
    out.redraw();

    // The update check has answered for it, so no cached answer is asked for.
    expect(calls).toHaveLength(2);

    return out;
  };
  const updateButton = (out: any) => out.find('.ExtensionManager-coreHead .Button--primary')[0];

  test('is disabled when a refused extension has no release for the newer Flarum', async () => {
    const out = await refusing({ state: 'blocked' });

    out.should.contain('1 package has no release that works with Flarum v2.1.2');
    out.should.contain('no release for this Flarum — it refuses <2.1.2');
    expect(out.find('.ExtensionManager-coreState bdi')[0].textContent).toBe('<2.1.2');
    out.should.not.have('.Alert--success');
    expect(updateButton(out).disabled).toBe(true);
  });

  test('names what composer.json requires when that stops it, and the command only where it can raise that', async () => {
    const out = await refusing({ state: 'blocked', to: 'v2.1.2', held: '>=2.1.0 <2.1.2' });

    out.should.contain('What composer.json requires of 1 package allows no version that works with Flarum v2.1.2');
    out.should.contain('composer.json requires >=2.1.0 <2.1.2 — this Flarum refuses <2.1.2');
    out.should.not.contain('has no release');
    out.should.not.contain('--repin');
    out.should.not.have('.Alert--success');
    expect(updateButton(out).disabled).toBe(true);

    calls = [];
    const pinned = await refusing({ state: 'blocked', to: 'v2.1.2', held: 'v2.1.1' }, () => {}, true);

    // One element for each word, which the stylesheet keeps in one piece.
    expect(pinned.find('.ExtensionManager-command')[0].textContent).toBe('php flarum extension-manager:update flarum/core --repin');
    expect(pinned.find('.ExtensionManager-command span').map((e: Element) => e.textContent)).toContain('--repin');

    // The button would name this one, too. The command doesn't.
    calls = [];
    const other: CoreRow = { package: 'acme/one', installed: '1.0.0', state: 'needs-update', requires: '~2.1.1', to: '1.1.0' };
    (await refusing({ state: 'blocked', to: 'v2.1.2', held: 'v2.1.1' }, () => {}, true, [other])).should.not.contain('--repin');
  });

  test('asks for a new check when the last one did not keep what the newer Flarum refuses', async () => {
    const out = mq(CorePanel, { starting: false, checkedAt: 1, onbegin: () => {}, onnightly: () => {} });

    calls[0].resolve({ current: '2.1.1', newest: { from: 'v2.1.1', to: 'v2.1.2' }, preflight: null });
    await flush();
    out.redraw();

    out.should.contain('Check for updates again first');
    out.should.not.have('.Alert--success');
    expect(updateButton(out).disabled).toBe(true);
    expect(calls).toHaveLength(1);
  });

  test('lists a refused extension that could not be checked, and does not say all is well', async () => {
    const begun: string[][] = [];
    const out = await refusing({ state: 'unknown' }, (p) => begun.push(p));

    out.should.contain('could not be checked');
    out.should.not.have('.Alert--success');

    updateButton(out).click();
    expect(text(modals[0].message)).toContain('1 extension listed below is updated with it');
    modals[0].onanswer(true);
    await flush();
    expect(begun).toEqual([['flarum/core', 'flarum/tags']]);
  });
});

describe('the run panel', () => {
  test('asks before undoing a failed run, and says how many database changes go back', () => {
    const out = mq(RunPanel, {
      run: run({ state: 'failed', error: 'boom', migrations: ['a', 'b'] }),
      driver: null,
      busy: false,
      stale: false,
      rollbackNote: null,
      onprogress: () => {},
      ondone: () => {},
      onrollback: () => {},
      ondismiss: () => {},
    });

    out.click('.ExtensionManager-error .Button');

    expect(calls.filter((c) => c.opts.url.endsWith('/rollback'))).toHaveLength(0);
    expect(modals).toHaveLength(1);
    expect(text(modals[0].message)).toContain('2 changes');
  });

  test('says why an update can no longer be undone, in place of the button', () => {
    const panel = (over: object) =>
      mq(RunPanel, {
        run: run({ state: 'done', undoable: true, undoRefused: null, ...over }),
        driver: null,
        busy: false,
        stale: false,
        rollbackNote: null,
        onprogress: () => {},
        ondone: () => {},
        onrollback: () => {},
        ondismiss: () => {},
      });

    const undoable = panel({});
    undoable.should.contain('Undo this update');
    undoable.should.not.have('.ExtensionManager-runNotice');

    const refused = panel({ undoable: false, undoRefused: 'Composer has been here' });
    refused.should.not.contain('Undo this update');
    expect(refused.find('.ExtensionManager-runNotice')[0].textContent).toContain('Composer has been here');
  });

  test('puts a failure in an alert region and progress in one polite status region', () => {
    const failed = mq(RunPanel, {
      run: run({ state: 'failed', error: 'boom', errorPhase: 'apply', errorItem: 'acme/one' }),
      driver: null,
      busy: false,
      stale: false,
      rollbackNote: null,
      onprogress: () => {},
      ondone: () => {},
      onrollback: () => {},
      ondismiss: () => {},
    });

    failed.should.have('.ExtensionManager-errorWhere[role="alert"]');
    expect(failed.find('[role="status"]')[0].textContent).toBe('');
  });

  test('a run of failed polls adds one alert, and a poll that lands takes it away', async () => {
    const panel: any = new (RunPanel as any)();
    panel.attrs = { run: run(), onprogress: () => {}, ondone: () => {} };
    panel.polling = true;

    panel.tick();
    for (let i = 0; i < 3; i++) {
      // The drive fails, then the read-only watch fails too.
      calls.shift()!.reject({ status: 502, alert: { type: 'error', content: 'core says no' } });
      await flush();
      calls.shift()!.reject({ status: 502, alert: { type: 'error', content: 'core says no' } });
      await flush();
      panel.tick();
    }

    expect(shown).toHaveLength(1);
    expect(shown[0][1]).toBe('core says no');

    calls.shift()!.resolve({ run: run(), idle: false });
    await flush();

    expect(dismissed).toEqual([1]);
    panel.polling = false;
  });

  test('reading progress while the files go in is not a failure to alert about', async () => {
    const panel: any = new (RunPanel as any)();
    panel.attrs = { run: run(), onprogress: () => {}, ondone: () => {} };

    panel.watch();
    calls.shift()!.reject({ status: 503, response: { errors: [{ code: 'extension_manager_updating' }] }, alert: { type: 'error', content: 'down' } });
    await flush();

    expect(shown).toHaveLength(0);
  });

  test('a forum that needs the admin says what to do, in its own words', () => {
    alertOnce().handler({
      status: 503,
      response: { errors: [{ code: 'extension_manager_stuck', detail: 'Delete the vendor/ folder' }] },
      alert: { type: 'error', content: 'Something went wrong' },
    } as any);

    expect(shown[0][1]).toBe('Delete the vendor/ folder');
  });

  test.each(['file_unwritable', 'file_unreadable', 'lock_failed'])('a run stopped by %s names the file, not "something went wrong"', (code) => {
    alertOnce().handler({
      status: 500,
      response: { errors: [{ code, detail: 'Cannot write /srv/forum/storage' }] },
      alert: { type: 'error', content: 'Something went wrong' },
    } as any);

    expect(shown[0][1]).toBe('Cannot write /srv/forum/storage');
  });

  test('the reason replaces a general alert shown before it, once', () => {
    const alert = alertOnce();
    const unwritable = { status: 500, response: { errors: [{ code: 'file_unwritable', detail: 'Cannot write /srv/forum/storage' }] } } as any;

    alert.handler({ status: 502, alert: { type: 'error', content: 'Something went wrong' } } as any);
    alert.handler(unwritable);
    alert.handler(unwritable);

    expect(shown.map((args) => args[1])).toEqual(['Something went wrong', 'Cannot write /srv/forum/storage']);
    expect(dismissed).toEqual([1]);
  });

  test('a Stop answered after the next update began changes nothing on it', async () => {
    const progress: any[] = [];
    const panel: any = new (RunPanel as any)();
    panel.attrs = { run: run({ phase: 'fetch' }), onprogress: (d: any) => progress.push(d), ondone: (r: any) => progress.push(r) };

    panel.stop('r1');
    panel.attrs = { ...panel.attrs, run: run({ id: 'r2', phase: 'plan' }) };
    calls.shift()!.resolve({ run: run({ state: 'failed' }) });
    await flush();

    expect(progress).toEqual([]);
  });

  test('an undo names the update it was confirmed for', () => {
    const panel: any = new (RunPanel as any)();
    panel.attrs = { run: run({ state: 'done' }), onrollback: () => {} };

    panel.rollback('r1');

    expect(calls[0].opts.body).toEqual({ run: 'r1' });
  });

  test('alertOnce shows again only after clear()', () => {
    const once = alertOnce();
    const e: any = { alert: { type: 'error', content: 'x' } };

    once.handler(e);
    once.handler(e);
    once.clear();
    once.handler(e);

    expect(shown).toHaveLength(2);
  });
});

describe('Discover', () => {
  test('"Show more" pages through the searched query, and a new search clears its Loading…', async () => {
    const tab: any = new (DiscoverTab as any)();
    tab.attrs = { starting: false, oninstall: () => {} };

    tab.query = 'seo';
    tab.search();
    calls.shift()!.resolve({ results: [{ name: 'acme/seo' }], more: true });
    await flush();
    calls.shift(); // the compatibility pass

    // Typed but not searched yet: the next page must still be the one for "seo".
    tab.query = 'seo tools';
    tab.showMore();
    expect(calls[0].opts.url).toContain('q=seo&');
    expect(tab.loadingMore).toBe(true);

    const stalePage = calls.shift()!;
    tab.search();
    expect(tab.loadingMore).toBe(false);

    stalePage.resolve({ results: [{ name: 'acme/old-page-2' }], more: true });
    await flush();

    expect(tab.loadingMore).toBe(false);
    expect(tab.results.map((r: any) => r.name)).toEqual(['acme/seo']);
  });

  test('"Show more" carries on from the page the server answered with, not the one asked for', async () => {
    const tab: any = new (DiscoverTab as any)();
    tab.attrs = { starting: false, oninstall: () => {} };

    tab.search();
    calls.shift()!.resolve({ results: [{ name: 'acme/one' }], more: true, page: 2 });
    await flush();
    calls.shift(); // the compatibility pass

    tab.showMore();
    expect(calls[0].opts.url).toContain('page=3&');
    calls.shift()!.resolve({ results: [{ name: 'acme/two' }], more: true, page: 5 });
    await flush();
    calls.shift();

    tab.showMore();
    expect(calls[0].opts.url).toContain('page=6&');
  });

  describe('a replaced or abandoned package', () => {
    const tab = (verdicts: Record<string, any>, installedNames: string[] = []): any => {
      const t: any = new (DiscoverTab as any)();
      t.attrs = { starting: false, oninstall: () => {} };
      t.verdicts = verdicts;
      t.installedNames = installedNames;
      return t;
    };
    const ok = { compatible: true, version: '1.0.0', requires: '^2.0', stability: 'stable', replaced: false, replacedBy: null };
    const found = { name: 'acme/a', abandoned: 'acme/b', installed: false };
    const actions = (t: any): any[] => t.cardActionItems(found, t.verdicts['acme/a']).toArray();
    const label = (vnode: any) => text(vnode?.children?.map((c: any) => c.children ?? c));

    test('offers the replacement the search named until the verdict arrives, then only what the verdict names', () => {
      expect(tab({}).replacement(found, undefined)).toBe('acme/b');

      // A cycle: the server followed the chain and found nothing usable.
      const t = tab({ 'acme/a': { ...ok, replaced: true, replacedBy: null }, 'acme/b': ok });
      expect(t.replacement(found, t.verdicts['acme/a'])).toBeNull();
      expect(actions(t)).toHaveLength(0);
    });

    test('does not offer a replacement that is itself replaced', () => {
      const t = tab({ 'acme/a': { ...ok, replaced: true, replacedBy: 'acme/b' }, 'acme/b': { ...ok, replaced: true } });

      expect(actions(t)).toHaveLength(0);

      t.verdicts['acme/b'] = ok;
      expect(label(actions(t)[0])).toContain('Install acme/b');
    });

    test('says "installed as" only for a repository that moved', () => {
      const abandoned = tab({ 'acme/a': { ...ok, replaced: true, replacedBy: 'acme/b' } }, ['acme/b']);
      const moved = tab({ 'acme/a': { ...ok, replaced: true, replacedBy: 'acme/b', moved: true } }, ['acme/b']);

      expect(label(actions(abandoned)[0])).toBe('acme/b is installed');
      expect(label(actions(moved)[0])).toBe('installed as acme/b');
    });
  });

  test('the search box has a label and the categories are one Tab stop', () => {
    const out = mq(DiscoverTab, { starting: false, oninstall: () => {} });

    expect(out.find('input[type="search"]')[0].getAttribute('aria-label')).toBe(
      app.translator.trans('flarum-extension-manager.admin.sections.discover.search', {}, true)
    );
    expect(out.find('[role="radio"]').map((b: HTMLElement) => b.getAttribute('tabindex'))).toEqual(['0', '-1', '-1', '-1', '-1']);
  });
});

describe('History', () => {
  test('offers Undo on the entry that can still be undone, and nowhere else', () => {
    const undone: number[] = [];
    const out = mq(HistoryTab, {
      history: [
        { id: 'r2', at: 1, state: 'failed', mode: 'update' },
        { id: 'r1', at: 0, state: 'done', mode: 'update' },
      ],
      installed: [],
      undoable: 'r2',
      rollingBack: false,
      onundo: () => undone.push(1),
    });

    const buttons = out.find('.ExtensionManager-historyItem .Button');
    expect(buttons).toHaveLength(1);

    buttons[0].click();
    expect(undone).toEqual([1]);
  });

  test('says why the dismissed latest update can no longer be undone, on its entry only', () => {
    const page: any = new (ExtensionManagerPage as any)();
    page.run = run({ state: 'done', undoable: false, undoRefused: 'Composer has been here' });

    page.dismissed = false;
    expect(page.undoRefusedInHistory()).toBeNull();

    page.dismissed = true;
    const out = mq(HistoryTab, {
      history: [
        { id: 'r1', at: 1, state: 'done', mode: 'update' },
        { id: 'r0', at: 0, state: 'done', mode: 'update' },
      ],
      installed: [],
      undoable: page.undoableFromHistory(),
      undoRefused: page.undoRefusedInHistory(),
      onundo: () => {},
    });

    out.should.not.have('.ExtensionManager-historyUndo');
    expect(out.find('.ExtensionManager-historyItem').map((item: HTMLElement) => item.textContent?.includes('Composer has been here'))).toEqual([
      true,
      false,
    ]);
  });

  test('the Installed library filter exposes its state and limits bulk updates to visible packages', () => {
    const started: string[][] = [];
    let activeFilter = '';
    const out = mq({
      view: () => m(InstalledTab, {
        installed: [
          { id: 'acme-polls', package: 'acme/polls', name: 'Polls', version: '1.0.0', update: { to: '1.1.0' } },
          { id: 'acme/library', package: 'acme/library', name: 'Library', version: '1.0.0', library: true, update: { to: '1.1.0' } },
        ],
        activeFilter,
        onfilter: (filter) => { activeFilter = filter; },
        updates: { available: {}, checkedAt: null, stale: false, uncheckable: [], tracking: [] },
        checking: false,
        starting: false,
        oncheck: () => {},
        onstart: (packages) => { started.push(packages); },
      }),
    });
    const filter = '.ExtensionManager-installedFilter button';

    expect(out.find(filter)[0].getAttribute('aria-pressed')).toBe('false');
    expect(out.find('.ExtensionManager-grid .ExtensionManager-card')).toHaveLength(2);
    out.click(filter);
    expect(out.find(filter)[0].getAttribute('aria-pressed')).toBe('true');
    expect(out.find('.ExtensionManager-grid .ExtensionManager-card')).toHaveLength(1);
    out.click('.ExtensionManager-updateAll button');
    expect(started).toEqual([['acme/library']]);
    out.click(filter);
    expect(out.find(filter)[0].getAttribute('aria-pressed')).toBe('false');
    expect(out.find('.ExtensionManager-grid .ExtensionManager-card')).toHaveLength(2);
  });

  test('the Installed library filter explains when there are no direct libraries', () => {
    const out = mq(InstalledTab, { installed: [], activeFilter: 'libraries', updates: {} });

    out.should.contain('No libraries are installed directly.');
  });

  test('updating all asks about every extension it updates, not only the pinned ones', async () => {
    const tab: any = new (InstalledTab as any)();
    const started: any[] = [];
    tab.attrs = { onstart: (...args: any[]) => started.push(args) };
    const pinned = { package: 'acme/polls', name: 'Polls', constraint: '1.0.0', update: { to: '1.1.0' } };

    tab.confirmRepin([pinned], ['acme/polls', 'acme/likes', 'acme/tags']);

    expect(text(modals[0].title)).toBe('Update these 3 packages?');
    expect(text(modals[0].message)).toContain('The package listed below is required at an exact version');

    modals[0].onanswer(true);
    await flush();
    expect(started).toEqual([[['acme/polls', 'acme/likes', 'acme/tags'], 'update', true]]);
  });

  test('a dismissed failed run is offered for undo from History, through the same confirmation', () => {
    const page: any = new (ExtensionManagerPage as any)();
    page.run = run({ state: 'failed', migrations: ['m'] });
    page.dismissed = true;

    expect(page.undoableFromHistory()).toBe('r1');

    page.rollBackFromHistory();
    expect(modals).toHaveLength(1);
    expect(text(modals[0].message)).toContain('1 change)');

    // While the panel is on screen it has the button, so History does not.
    page.dismissed = false;
    expect(page.undoableFromHistory()).toBeNull();
  });
});

describe('the page', () => {
  test.each([false, true])('checks refreshed inventory before navigating after an install (library: %s)', async (library) => {
    const page = new ExtensionManagerPage();
    const decisions: Array<{ reload: boolean; open: string | null }> = [];
    Object.assign(page, {
      reloadIfSelf: (finished: any) => {
        decisions.push(reloadAfter(finished, 'flarum/extension-manager', (name) =>
          page.installed.some((entry) => entry.package === name && !entry.library)
        ));
      },
    });
    const finished = run({ state: 'done', mode: 'install', packages: ['acme/new'] });

    page.runEnded(finished);
    expect(decisions).toEqual([]);
    calls.shift()!.resolve({ host: {}, installed: [{ package: 'acme/new', library }], run: finished });
    await flush();

    expect(decisions).toEqual([{ reload: true, open: library ? null : 'acme/new' }]);
  });

  test('refreshes the admin without guessing a route if the installed inventory cannot be loaded', async () => {
    const page = new ExtensionManagerPage();
    const decisions: Array<{ reload: boolean; open: string | null }> = [];
    Object.assign(page, {
      reloadIfSelf: (finished: any) => {
        decisions.push(reloadAfter(finished, 'flarum/extension-manager', () => false));
      },
    });

    page.runEnded(run({ state: 'done', mode: 'install', packages: ['acme/new'] }));
    calls.shift()!.reject({ status: 500 });
    await flush();

    expect(decisions).toEqual([{ reload: true, open: null }]);
  });

  test('a /state reply that left before Update was pressed does not take the new run away', async () => {
    const page: any = new (ExtensionManagerPage as any)();

    page.load();
    const late = calls.shift()!;

    page.start(['acme/one']);
    // The run panel is loaded first.
    await waitFor(() => calls.length);
    calls.shift()!.resolve({ run: run({ id: 'new', state: 'pending' }), driver: 'browser' });
    await flush();

    late.resolve({ host: {}, installed: [], history: [], run: null, runIsStale: false });
    await flush();

    expect(page.run.id).toBe('new');
  });

  test('overlapping loads: the newest reply wins whatever order they land in', async () => {
    const page: any = new (ExtensionManagerPage as any)();

    page.load();
    page.load();
    const [older, newer] = calls;

    newer.resolve({ host: {}, installed: [], history: [], run: run({ id: 'newer', state: 'done' }), runIsStale: false });
    await flush();
    older.resolve({ host: {}, installed: [], history: [], run: null, runIsStale: false });
    await flush();

    expect(page.run.id).toBe('newer');
  });
});
