import app from 'flarum/admin/app';
import type RequestError from 'flarum/common/utils/RequestError';
import { alertError, serverMessage } from '../errors';
import { confirmRollback, requestRollback } from '../rollback';
import { loadRunPanel, runPanelReady } from '../runPanel';
import { cardOffers, dismissalApplies, hidesPage, reloadAfter, requestSequence, runIsLive, showingRun } from '../runState';
import type {
  CheckPayload,
  Installed,
  HistoryEntry,
  HostReport,
  RollbackPayload,
  Run,
  RunMode,
  StartPayload,
  StatePayload,
  StepPayload,
  Updates,
} from '../types';
import ExtensionPage, { type ExtensionPageAttrs } from 'flarum/admin/components/ExtensionPage';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import ItemList from 'flarum/common/utils/ItemList';
import type { TabItem } from 'flarum/common/components/Tabs';
import type Mithril from 'mithril';
import LazyComponent from './LazyComponent';
import LoadError from './LoadError';

/** This extension's own package: updating it means this page's code is out of date. */
const SELF_PACKAGE = 'flarum/extension-manager';

/** Each tab is a chunk of its own: this page's code is part of every admin page, and few of those are this one. */
const tabs = {
  discover: () => import('./DiscoverTab'),
  installed: () => import('./InstalledTab'),
  history: () => import('./HistoryTab'),
  sources: () => import('./SourcesTab'),
  host: () => import('./HostTab'),
};

export interface ExtensionManagerPageAttrs extends ExtensionPageAttrs {
  /** The dashboard's update banner links here with ?tab=installed. */
  tab?: string;
}

export default class ExtensionManagerPage extends ExtensionPage<ExtensionManagerPageAttrs> {
  // Not `loading`, which AdminPage uses for its Save button.
  firstLoad = true;

  /** Set when the first load fails or never arrives, so the page can say so. */
  loadError: string | null = null;
  /** The exception's own text, shown under the translated message when there is one. */
  loadErrorDetail: string | null = null;
  /** The 10-second safety net for the first load, cleared when the page goes. */
  protected loadTimeout: ReturnType<typeof setTimeout> | null = null;
  host: HostReport | null = null;
  installed: Installed[] = [];
  protected installedFilter = '';
  updates: Updates = { available: {}, checkedAt: null, stale: true, uncheckable: [], tracking: [] };
  checking = false;
  history: HistoryEntry[] = [];
  run: Run | null = null;
  driver: string | null = null;
  busy = false;
  stale = false;
  starting = false;
  rollbackNote: string | null = null;
  dismissed = false;
  protected left = false;
  /** An undo started from the History tab, while the run panel is dismissed. */
  rollingBack = false;

  /** Only the newest `/state` reply is used; see runState.requestSequence. */
  protected loads = requestSequence();

  /** Dismissal is remembered by run, so a new run is never dismissed before it starts. */
  protected static DISMISS_KEY = 'extension-manager.dismissedRun';

  protected storedDismissal(): string | null {
    try {
      return localStorage.getItem(ExtensionManagerPage.DISMISS_KEY);
    } catch {
      // Private browsing. The panel reappears, which is the safe way round.
      return null;
    }
  }

  protected rememberDismissed(id: string | null) {
    if (!id) return;

    try {
      localStorage.setItem(ExtensionManagerPage.DISMISS_KEY, id);
    } catch {
      // Private browsing: it reappears next load, which is the safe way round.
    }
  }

  protected forgetDismissed() {
    try {
      localStorage.removeItem(ExtensionManagerPage.DISMISS_KEY);
    } catch {
      // Private browsing: nothing was stored.
    }
  }

  oninit(vnode: Mithril.Vnode<ExtensionManagerPageAttrs, this>) {
    super.oninit(vnode);

    this.preloadTab(this.attrs.tab || 'discover');
    this.attemptLoad();
  }

  /** Fetched alongside the page's state, or the open tab would wait for one and then the other. */
  protected preloadTab(tab: unknown) {
    // From the URL, so it can be anything: "constructor", or an object.
    if (typeof tab !== 'string' || !Object.prototype.hasOwnProperty.call(tabs, tab)) return;

    // The tab says so itself when it can't be loaded.
    LazyComponent.fetch(tabs[tab as keyof typeof tabs]).catch(() => {});
  }

  /** The first load, and each "Try again": guarded by the timeout, and never allowed to throw. */
  attemptLoad() {
    this.firstLoad = true;

    // Before the load, so it still fires when the load throws.
    this.armLoadTimeout();

    // Mithril abandons a component whose oninit throws, which would leave the spinner up with no reason given.
    try {
      this.load();
    } catch (e) {
      this.loadError = app.translator.trans('flarum-extension-manager.admin.page.load_failed', {}, true);
      this.loadErrorDetail = e instanceof Error && e.message ? e.message : null;
      this.firstLoad = false;
    }
  }

  /** Gives the first load ten seconds before saying it never arrived. */
  armLoadTimeout() {
    if (this.loadTimeout !== null) clearTimeout(this.loadTimeout);

    this.loadTimeout = setTimeout(() => {
      this.loadTimeout = null;

      if (this.firstLoad) {
        this.loadError = app.translator.trans('flarum-extension-manager.admin.page.load_timeout', {}, true);
        this.firstLoad = false;
        m.redraw();
      }
    }, 10000);
  }

  /** A timer that outlives its page fires into whatever the admin opened next. */
  onremove(vnode: Mithril.VnodeDOM<ExtensionManagerPageAttrs, this>) {
    super.onremove(vnode);
    this.left = true;

    if (this.loadTimeout !== null) {
      clearTimeout(this.loadTimeout);
      this.loadTimeout = null;
    }
  }

  load(onSettled?: () => void) {
    this.loadError = null;
    this.loadErrorDetail = null;
    const ticket = this.loads.next();

    app
      .request<StatePayload>({ method: 'GET', url: app.forum.attribute('apiUrl') + '/extension-manager/state' })
      .then((data) => {
        if (!this.loads.isCurrent(ticket)) return;

        this.host = data.host;
        this.installed = data.installed || [];
        this.history = data.history || [];
        // The second half of an undo runs on this request; say if it could not.
        if (data.undoError) app.alerts.show({ type: 'error' }, data.undoError);
        this.updates = data.updates || this.updates;
        // An unfinished run is picked straight back up: its state is on disk.
        this.run = data.run || null;
        this.stale = !!data.runIsStale;

        // Never for a run that is still going.
        this.dismissed = dismissalApplies(this.run, this.storedDismissal());

        this.firstLoad = false;
        m.redraw();
      })
      .catch((e) => {
        if (!this.loads.isCurrent(ticket)) return;

        this.loadError = serverMessage(e) || app.translator.trans('flarum-extension-manager.admin.page.load_failed', {}, true);
        this.firstLoad = false;
        m.redraw();
      })
      .finally(onSettled);
  }

  /**
   * The page around the tabs: the first load, a load that failed, and the run
   * panel. While a run is live the panel is the only thing on screen, so nobody
   * is offered a second run the server would refuse.
   */
  pageTabs(vnode: Mithril.VnodeDOM<ExtensionManagerPageAttrs, this>, tabs: TabItem[]): Mithril.Children {
    if (this.firstLoad) {
      return (
        <div className="ExtensionPage-settings">
          <div className="container">
            <LoadingIndicator />
          </div>
        </div>
      );
    }

    if (this.loadError && !this.host) {
      return (
        <div className="ExtensionPage-settings">
          <div className="container">
            <LoadError message={this.loadError} detail={this.loadErrorDetail} onretry={() => this.attemptLoad()} />
          </div>
        </div>
      );
    }

    return [
      this.showingRun() ? (
        <div className="ExtensionPage-settings ExtensionManager-runContainer">
          <div className="container">{this.runPanel()}</div>
        </div>
      ) : null,
      this.hidesPage() ? null : super.pageTabs(vnode, tabs),
    ];
  }

  /**
   * The page's tabs, with the number of updates waiting on Installed. Finding
   * extensions is what most people open this page for, so Discover is first.
   */
  pageTabItems(): ItemList<TabItem> {
    const items = super.pageTabItems();
    const updates = this.updateCount();

    items.add('discover', { id: 'discover', label: app.translator.trans('flarum-extension-manager.admin.sections.discover.title') }, 50);
    items.add(
      'installed',
      {
        id: 'installed',
        label: app.translator.trans('flarum-extension-manager.admin.sections.installed.title', { count: this.installed.length }),
        badge: updates || undefined,
      },
      40
    );
    items.add('history', { id: 'history', label: app.translator.trans('flarum-extension-manager.admin.sections.queue.title') }, 30);
    items.add('sources', { id: 'sources', label: app.translator.trans('flarum-extension-manager.admin.composer.title') }, 20);
    items.add('host', { id: 'host', label: app.translator.trans('flarum-extension-manager.admin.host.title') }, 10);

    return items;
  }

  pageTabContent(tab: string, vnode: Mithril.VnodeDOM<ExtensionManagerPageAttrs, this>): Mithril.Children {
    const content = this.managerTab(tab);

    if (content === null) return super.pageTabContent(tab, vnode);

    return <div className={'ExtensionPage-settings ExtensionManager-tab ExtensionManager-tab--' + tab}>{content}</div>;
  }

  /** The content of one of this page's own tabs, or null for a tab that isn't one. */
  protected managerTab(tab: string): Mithril.Children {
    switch (tab) {
      case 'discover':
        return this.discoverTab();
      case 'installed':
        return this.installedTab();
      case 'history':
        return this.historyTab();
      case 'sources':
        return this.sourcesTab();
      case 'host':
        return this.hostTab();
      default:
        return null;
    }
  }

  discoverTab(): Mithril.Children {
    return LazyComponent.of(tabs.discover, { starting: this.starting, oninstall: (name: string) => this.start([name], 'install') });
  }

  installedTab(): Mithril.Children {
    return LazyComponent.of(tabs.installed, {
      installed: this.installed,
      activeFilter: this.installedFilter,
      onfilter: (filter: string) => this.selectInstalledFilter(filter),
      updates: this.updates,
      checking: this.checking,
      starting: this.starting,
      oncheck: () => this.checkNow(),
      onstart: this.start.bind(this),
    });
  }

  selectInstalledFilter(filter: string): void {
    this.installedFilter = filter;
  }

  historyTab(): Mithril.Children {
    return LazyComponent.of(tabs.history, {
      history: this.history,
      installed: this.installed,
      undoable: this.undoableFromHistory(),
      undoRefused: this.undoRefusedInHistory(),
      rollingBack: this.rollingBack,
      onundo: () => this.rollBackFromHistory(),
    });
  }

  sourcesTab(): Mithril.Children {
    return LazyComponent.of(tabs.sources, {});
  }

  hostTab(): Mithril.Children {
    return LazyComponent.of(tabs.host, { host: this.host, onchange: () => this.load() });
  }

  /** A finished run keeps its panel, and its log, until somebody dismisses it. */
  showingRun(): boolean {
    return showingRun(this.run, this.dismissed);
  }

  /** Whether a run is still going. */
  runIsLive(): boolean {
    return runIsLive(this.run);
  }

  /** The page's own content is suppressed only while something is happening. */
  protected hidesPage(): boolean {
    return hidesPage(this.run, this.dismissed);
  }

  /**
   * Reloads the page, once per run and outcome, when the run changed what it is
   * running or installed. The admin sidebar is built from the page payload.
   * See reloadAfter().
   */
  protected reloadIfSelf(run: Run | null) {
    const { reload, open: installed } = reloadAfter(run, SELF_PACKAGE, (name) =>
      this.installed.some((entry) => entry.package === name && !entry.library)
    );
    if (!run || !reload) return;

    const key = 'extension-manager.reloaded.' + run.id + '.' + run.state;

    try {
      if (sessionStorage.getItem(key)) return;
      sessionStorage.setItem(key, '1');
    } catch (e) {
      return; // No way to remember it: better a stale page than a reload loop.
    }

    const extension = installed ? this.installed.find((entry) => entry.package === installed && !entry.library) : undefined;
    if (extension) {
      // The run is dismissed first, or its panel would greet them on the way back.
      this.dismissed = true;
      this.rememberDismissed(run.id);
      // app.route() is a route path ("/extension/x"), not a URL; the admin
      // routes on the hash. Set synchronously, so the reload lands on it.
      window.location.hash = app.route('extension', { id: extension.id });
    }

    window.location.reload();
  }

  runPanel(): Mithril.Children {
    return LazyComponent.of(loadRunPanel, {
      run: this.run,
      driver: this.driver,
      busy: this.busy,
      stale: this.stale,
      rollbackNote: this.rollbackNote,
      ondismiss: () => this.dismissRun(),
      onprogress: (data: StepPayload) => this.runProgressed(data),
      ondone: (run: Run | null) => this.runEnded(run),
      onrollback: (data: RollbackPayload) => this.rolledBack(data),
    });
  }

  /** Rejects when the page was left meanwhile: a run it started then would have nothing to move it along. */
  protected async runPanelReady(): Promise<void> {
    await runPanelReady();

    if (this.left) throw new Error('The page was left before the run started.');
  }

  dismissRun() {
    this.dismissed = true;
    this.rememberDismissed(this.run?.id ?? null);
    this.rollbackNote = null;
  }

  runProgressed(data: StepPayload) {
    this.run = data.run;
    this.busy = !!data.busy;
    this.stale = !!data.stale;
  }

  runEnded(run: Run | null) {
    this.run = run;
    if (run?.mode === 'install') {
      this.load(() => {
        if (!this.left && this.run?.id === run.id) this.reloadIfSelf(run);
      });
      return;
    }

    this.load();
    this.reloadIfSelf(run);
  }

  rolledBack(data: RollbackPayload) {
    this.run = data.run;
    this.rollbackNote = data.next || null;
    this.load();
    this.reloadIfSelf(data.run);
  }

  /**
   * The run History may offer to undo: the latest one, which is what the
   * rollback endpoint acts on, once its panel (which has the same button) has
   * been dismissed.
   */
  undoableFromHistory(): string | null {
    const run = this.run;

    return run && !this.showingRun() && (run.state === 'failed' || run.state === 'done') && run.undoable !== false ? run.id : null;
  }

  /** The latest run and why it cannot be undone, where History would otherwise offer it. */
  undoRefusedInHistory(): { id: string; reason: string } | null {
    const run = this.run;

    return run?.undoRefused && !this.showingRun() ? { id: run.id, reason: run.undoRefused } : null;
  }

  rollBackFromHistory() {
    const run = this.run;
    if (!run || this.rollingBack) return;

    confirmRollback(run, () => {
      this.rollingBack = true;
      m.redraw();

      requestRollback(run.id)
        .then((data) => {
          this.rollingBack = false;
          // Forgotten in storage too, or the load below would hide the panel again.
          this.dismissed = false;
          this.forgetDismissed();
          this.rolledBack(data);
          m.redraw();
        })
        .catch(() => {
          this.rollingBack = false;
          m.redraw();
        });
    });
  }

  /**
   * @param mode 'install' adds a package that is not here yet: `composer update`
   *        on one does nothing and exits 0, so the wrong mode would report success.
   */
  start(packages: string[], mode: RunMode = 'update', repin = false, nightly = false) {
    this.starting = true;
    this.rollbackNote = null;
    m.redraw();

    this.runPanelReady()
      .then(() =>
        app.request<StartPayload>({
          method: 'POST',
          url: app.forum.attribute('apiUrl') + '/extension-manager/update',
          body: { packages, mode, repin, nightly },
          errorHandler: alertError('flarum-extension-manager.admin.run.start_failed'),
        })
      )
      .then((data) => {
        this.starting = false;
        // Only once the new run exists, or the panel would come back on the old one.
        this.dismissed = false;
        // A /state reply already on its way predates this run, and would put the old one back.
        this.loads.invalidate();
        this.run = data.run;
        this.driver = data.driver || null;
        m.redraw();
      })
      .catch((e) => {
        this.starting = false;
        // Refused because a run is already going (409): load that run, so it can be watched.
        if ((e as RequestError | null)?.status === 409) {
          this.dismissed = false;
          this.load();
        }
        m.redraw();
      });
  }

  /** Updates across the installed inventory, excluding Flarum itself. */
  updateCount(): number {
    return this.installed.filter((e) => cardOffers(e).update).length;
  }

  checkNow() {
    this.checking = true;
    m.redraw();

    app
      .request<CheckPayload>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/extension-manager/check',
        errorHandler: alertError(),
      })
      .then((data) => {
        this.updates = data.updates || this.updates;
        this.checking = false;
        // The cards carry their own copy of each update, which the check doesn't return.
        this.load();
      })
      .catch(() => {
        this.checking = false;
        m.redraw();
      });
  }
}
