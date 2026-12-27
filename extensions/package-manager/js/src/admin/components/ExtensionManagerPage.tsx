import app from 'flarum/admin/app';
import type RequestError from 'flarum/common/utils/RequestError';
import { alertError, errorPayload, serverMessage } from '../errors';
import { confirmRollback, requestRollback } from '../rollback';
import { cardOffers, dismissalApplies, hidesPage, reloadAfter, requestSequence, runIsLive, showingRun, sortForGrid } from '../runState';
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
import Link from 'flarum/common/components/Link';
import Button from 'flarum/common/components/Button';
import Icon from 'flarum/common/components/Icon';
import Alert from 'flarum/common/components/Alert';
import humanTime from 'flarum/common/helpers/humanTime';
import classList from 'flarum/common/utils/classList';
import ItemList from 'flarum/common/utils/ItemList';
import type { TabItem } from 'flarum/common/components/Tabs';
import type Mithril from 'mithril';
import HostPanel from './HostPanel';
import TrashPanel from './TrashPanel';
import RunPanel from './RunPanel';
import DiscoverTab from './DiscoverTab';
import CorePanel from './CorePanel';
import SourcesTab from './SourcesTab';
import HistoryTab from './HistoryTab';

/** This extension's own package: updating it means this page's code is out of date. */
const SELF_PACKAGE = 'flarum/extension-manager';

/** Flarum's id for an extension package, as core derives it (Extension::nameToId). */
function extensionId(name: string): string {
  const at = name.indexOf('/');
  const pkg = at < 0 ? name : name.slice(at + 1);
  return (at < 0 ? name : name.slice(0, at)) + '-' + pkg.replace(/flarum-ext-|flarum-/g, '');
}

type CheckAge = 'fresh' | 'recent' | 'overdue';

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

    this.attemptLoad();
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

    if (this.loadTimeout !== null) {
      clearTimeout(this.loadTimeout);
      this.loadTimeout = null;
    }
  }

  load() {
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
      });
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
      // Nothing loaded at all. Say what happened and offer the one useful action.
      return (
        <div className="ExtensionPage-settings">
          <div className="container">
            <Alert type="error" dismissible={false} className="ExtensionManager-alert">
              {this.loadError}
              {this.loadErrorDetail ? <code className="ExtensionManager-alertDetail">{this.loadErrorDetail}</code> : null}
            </Alert>
            <Button className="Button" onclick={() => this.attemptLoad()}>
              {app.translator.trans('flarum-extension-manager.admin.page.try_again')}
            </Button>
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
    let content: Mithril.Children;

    switch (tab) {
      case 'discover':
        content = <DiscoverTab starting={this.starting} oninstall={(name: string) => this.start([name], 'install')} />;
        break;
      case 'installed':
        content = this.installedTab();
        break;
      case 'history':
        content = (
          <HistoryTab
            history={this.history}
            installed={this.installed}
            undoable={this.undoableFromHistory()}
            rollingBack={this.rollingBack}
            onundo={() => this.rollBackFromHistory()}
          />
        );
        break;
      case 'sources':
        content = <SourcesTab />;
        break;
      case 'host':
        content = (
          <>
            <HostPanel host={this.host} onchange={() => this.load()} />
            <TrashPanel />
          </>
        );
        break;
      default:
        return super.pageTabContent(tab, vnode);
    }

    return <div className={'ExtensionPage-settings ExtensionManager-tab ExtensionManager-tab--' + tab}>{content}</div>;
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
   * running: this extension's own code, Flarum's, or a new extension the admin
   * sidebar doesn't have yet. See reloadAfter().
   */
  protected reloadIfSelf(run: Run | null) {
    const { reload, open: installed } = reloadAfter(run, SELF_PACKAGE);
    if (!run || !reload) return;

    const key = 'extension-manager.reloaded.' + run.id + '.' + run.state;

    try {
      if (sessionStorage.getItem(key)) return;
      sessionStorage.setItem(key, '1');
    } catch (e) {
      return; // No way to remember it: better a stale page than a reload loop.
    }

    if (installed) {
      // The run is dismissed first, or its panel would greet them on the way back.
      this.dismissed = true;
      this.rememberDismissed(run.id);
      // app.route() is a route path ("/extension/x"), not a URL; the admin
      // routes on the hash. Set synchronously, so the reload lands on it.
      window.location.hash = app.route('extension', {
        id: this.installed.find((e) => e.package === installed)?.id ?? extensionId(installed),
      });
    }

    window.location.reload();
  }

  runPanel() {
    return (
      <RunPanel
        run={this.run}
        driver={this.driver}
        busy={this.busy}
        stale={this.stale}
        rollbackNote={this.rollbackNote}
        ondismiss={() => {
          this.dismissed = true;
          this.rememberDismissed(this.run?.id ?? null);
          this.rollbackNote = null;
        }}
        onprogress={(data: StepPayload) => {
          this.run = data.run;
          this.busy = !!data.busy;
          this.stale = !!data.stale;
        }}
        ondone={(run: Run | null) => {
          this.run = run;
          // Versions on the cards are stale the moment an update lands.
          this.load();
          this.reloadIfSelf(run);
        }}
        onrollback={(data: RollbackPayload) => this.rolledBack(data)}
      />
    );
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
   * Every package with a newer version, resolved together: two that each have
   * one can still be impossible to install side by side, and only asking about
   * them all finds that out before anything moves.
   */
  updateAll() {
    const updatable = this.installed.filter((e) => cardOffers(e).update);
    const names = updatable.map((e) => e.package);

    if (names.length === 0) return null;

    // Pinned ones need their requirement changed, which is asked for first.
    const pinned = updatable.filter((e) => cardOffers(e).repin);

    return (
      <div className="ExtensionManager-updateAll">
        <Button
          className="Button Button--primary"
          loading={this.starting}
          onclick={() => (pinned.length ? this.confirmRepin(pinned, names) : this.start(names))}
        >
          {names.length === 1
            ? app.translator.trans('flarum-extension-manager.admin.extensions.update_one', { name: updatable[0].name })
            : app.translator.trans('flarum-extension-manager.admin.updater.update_all', { count: names.length })}
        </Button>
      </div>
    );
  }

  /**
   * Raising a pin edits composer.json, so it is asked for in those words. The
   * request carries only a yes: the server takes the new version from its own
   * check, never from the browser.
   */
  confirmRepin(entry: Installed | Installed[], packages?: string[]) {
    const list = Array.isArray(entry) ? entry : [entry];
    const names = packages ?? list.map((e) => e.package);

    app
      .confirm({
        title: app.translator.trans('flarum-extension-manager.admin.extensions.repin_confirm_title', { count: names.length }),
        message: app.translator.trans('flarum-extension-manager.admin.extensions.repin_confirm', { count: list.length }),
        details: (
          <ul className="ExtensionManager-confirm-list">
            {list.map((e) => (
              <li key={e.package}>
                <code>{e.package}</code>{' '}
                <bdi>
                  {e.constraint} → {e.update?.to ?? '?'}
                </bdi>
              </li>
            ))}
          </ul>
        ),
        confirmText: app.translator.trans('flarum-extension-manager.admin.extensions.update'),
      })
      .then((confirmed) => confirmed && this.start(names, 'update', true));
  }

  confirmRemove(e: Installed) {
    app
      .confirm({
        title: app.translator.trans('flarum-extension-manager.admin.extensions.remove_confirm_title', { name: e.name }),
        message: app.translator.trans('flarum-extension-manager.admin.extensions.remove_confirm', { name: e.name }),
        confirmText: app.translator.trans('flarum-extension-manager.admin.extensions.remove'),
        danger: true,
      })
      .then((confirmed) => confirmed && this.start([e.package], 'remove'));
  }

  /**
   * @param mode 'install' adds a package that is not here yet: `composer update`
   *        on one does nothing and exits 0, so the wrong mode would report success.
   */
  start(packages: string[], mode: RunMode = 'update', repin = false, nightly = false) {
    this.starting = true;
    this.rollbackNote = null;
    m.redraw();

    app
      .request<StartPayload>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/extension-manager/update',
        body: { packages, mode, repin, nightly },
        errorHandler: alertError('flarum-extension-manager.admin.run.start_failed'),
      })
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

  /**
   * The installed tab: whether anything is newer, then Flarum itself, then
   * anything to update, then the cards.
   */
  installedTab() {
    return [
      this.checkLine(),
      <CorePanel
        starting={this.starting}
        checkedAt={this.updates?.checkedAt ?? null}
        onbegin={(pkgs: string[]) => this.start(pkgs)}
        onnightly={() => this.start(['flarum/core'], 'update', false, true)}
      />,
      this.updateAll(),
      this.grid(),
    ].filter(Boolean);
  }

  /** How many extensions "Update all" would update. Flarum itself has its own panel, and isn't one of them. */
  updateCount(): number {
    return this.installed.filter((e) => cardOffers(e).update).length;
  }

  coreHasUpdate(): boolean {
    return !!this.updates.available?.['flarum/core'];
  }

  /** What the last check found, always with its age and what it could not check. */
  checkLine() {
    const age = this.checkAge();
    const checkedAt = this.updates.checkedAt;

    return (
      <div className="ExtensionManager-checkline">
        <div>
          {age === 'overdue' ? <strong>{app.translator.trans('flarum-extension-manager.admin.updater.check_overdue')}</strong> : null}
          {checkedAt ? (
            <p className="helpText">
              {app.translator.trans('flarum-extension-manager.admin.updater.check_line', {
                summary: this.checkSummary(this.updateCount()),
                when: humanTime(new Date(checkedAt * 1000)),
                uncheckable: (this.updates.uncheckable || []).length,
                tracking: (this.updates.tracking || []).length,
              })}
            </p>
          ) : null}
        </div>
        {this.checkButton(age)}
      </div>
    );
  }

  /** The check line's first sentence: what the last check found. */
  checkSummary(n: number): string {
    const core = this.coreHasUpdate();
    const key = n === 0 ? (core ? 'core_newer' : 'up_to_date') : core ? 'some_newer_and_core' : 'some_newer';

    return app.translator.trans('flarum-extension-manager.admin.updater.' + key, { count: n }, true);
  }

  /** How hard to ask for a new check: more than a week old, or never, gets the prompt and a primary button. */
  checkAge(): CheckAge {
    const at = this.updates.checkedAt;
    if (!at) return 'overdue';

    const days = (Date.now() / 1000 - at) / 86400;

    return days < 1 ? 'fresh' : days <= 7 ? 'recent' : 'overdue';
  }

  checkButton(age: CheckAge) {
    return (
      <Button className={classList('Button', { 'Button--primary': age === 'overdue' })} loading={this.checking} onclick={() => this.checkNow()}>
        {age === 'fresh'
          ? app.translator.trans('flarum-extension-manager.admin.updater.check_now')
          : app.translator.trans('flarum-extension-manager.admin.updater.check_for_updates')}
      </Button>
    );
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

  /** Anything with a newer version first. */
  sorted(): Installed[] {
    return sortForGrid(this.installed);
  }

  cardIcon(e: Installed) {
    const name = e.library ? 'fas fa-box' : e.icon?.name;

    return (
      <span className={classList('ExtensionIcon ExtensionManager-icon', { 'ExtensionManager-icon--fallback': !e.icon })} style={e.icon}>
        {name ? <Icon name={name} /> : e.icon?.backgroundImage ? null : e.name.charAt(0)}
      </span>
    );
  }

  cardTop(e: Installed) {
    return [
      this.cardIcon(e),
      <div className="ExtensionManager-cardId">
        <div className="ExtensionManager-name">{e.name}</div>
        <div className="ExtensionManager-pkg">
          {e.library ? app.translator.trans('flarum-extension-manager.admin.extensions.library') : e.package}
        </div>
      </div>,
    ];
  }

  grid() {
    return (
      <div className="ExtensionManager-grid">
        {this.sorted().map((e) => (
          <div className={'ExtensionManager-card' + (cardOffers(e).highlight ? ' ExtensionManager-card--update' : '')} key={e.id}>
            {/* The extension's own settings page, the way the Extensions list opens it. A library has none. */}
            {e.library ? (
              <div
                className="ExtensionManager-cardTop"
                title={app.translator.trans('flarum-extension-manager.admin.extensions.library_why', {}, true)}
              >
                {this.cardTop(e)}
              </div>
            ) : (
              <Link
                className="ExtensionManager-cardTop"
                href={app.route('extension', { id: e.id })}
                title={app.translator.trans('flarum-extension-manager.admin.extensions.open_settings', { name: e.name }, true)}
              >
                {this.cardTop(e)}
              </Link>
            )}

            <div className="ExtensionManager-meta">
              <bdi>
                {e.update
                  ? `${e.update.from} → ${e.update.to}`
                  : e.version || app.translator.trans('flarum-extension-manager.admin.extensions.version_unknown')}
              </bdi>
            </div>

            <div className="ExtensionManager-foot">
              {/* What is true of this extension at the start, what can be done with it at the end. */}
              <span className="ExtensionManager-tags">
                {e.library ? (
                  <span
                    className="ExtensionManager-tag"
                    title={app.translator.trans('flarum-extension-manager.admin.extensions.library_why', {}, true)}
                  >
                    {app.translator.trans('flarum-extension-manager.admin.extensions.library')}
                  </span>
                ) : (
                  <span className={'ExtensionManager-tag' + (e.enabled ? ' ExtensionManager-tag--ok' : '')}>
                    {e.enabled
                      ? app.translator.trans('flarum-extension-manager.admin.extensions.enabled')
                      : app.translator.trans('flarum-extension-manager.admin.extensions.disabled')}
                  </span>
                )}
                {e.pathInstall ? (
                  <span
                    className="ExtensionManager-tag"
                    title={app.translator.trans('flarum-extension-manager.admin.extensions.path_install_why', {}, true)}
                  >
                    {app.translator.trans('flarum-extension-manager.admin.extensions.path_install')}
                  </span>
                ) : null}
              </span>

              <span className="ExtensionManager-actions">
                {e.update?.notes ? (
                  <Button
                    className="Button Button--link"
                    onclick={() =>
                      app.modal.show(() => import('./ReleaseNotesModal'), {
                        name: e.name,
                        package: e.package,
                        from: e.update!.from,
                        to: e.update!.to,
                      })
                    }
                  >
                    {app.translator.trans('flarum-extension-manager.admin.extensions.learn_more')}
                  </Button>
                ) : null}
                {cardOffers(e).update ? (
                  <Button
                    className="Button Button--primary"
                    disabled={this.starting}
                    onclick={() => (cardOffers(e).repin ? this.confirmRepin(e) : this.start([e.package]))}
                  >
                    {app.translator.trans('flarum-extension-manager.admin.extensions.update')}
                  </Button>
                ) : null}
                {cardOffers(e).remove ? (
                  <Button className="Button" disabled={this.starting} onclick={() => this.confirmRemove(e)}>
                    {app.translator.trans('flarum-extension-manager.admin.extensions.remove')}
                  </Button>
                ) : null}
              </span>
            </div>
          </div>
        ))}
      </div>
    );
  }
}
