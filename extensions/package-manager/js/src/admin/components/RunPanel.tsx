import app from 'flarum/admin/app';
import { alertOnce, errorPayload } from '../errors';
import alertControls from '../alertControls';
import keyedItems from '../keyedItems';
import { confirmRollback, requestRollback } from '../rollback';
import { canStop, isSwappingAnswer, PAUSE_AFTER, pollOutcome, runIsOver, shouldPoll, stillStopping } from '../runState';
import { confirmStop, requestStop } from '../stopRun';
import type { RollbackPayload, Run, StatePayload, StepPayload } from '../types';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import Icon from 'flarum/common/components/Icon';
import classList from 'flarum/common/utils/classList';
import ItemList from 'flarum/common/utils/ItemList';
import type RequestError from 'flarum/common/utils/RequestError';
import type Mithril from 'mithril';
import RunLog from './RunLog';

const PHASES = ['plan', 'fetch', 'apply', 'finalise'];

/** The runner's own step names ("register", "code cache"), which have a label for people. */
const STEPS = [
  'check_the_site',
  'work_out_what_changes',
  'check_file_permissions',
  'put_the_new_files_in_place',
  'register',
  'migrations',
  'assets',
  'caches',
  'code_cache',
  'other_extensions',
  'check_the_site_again',
  'tidy_the_trash',
];

/** A step's name for people. A package name is shown as it is. */
function stepLabel(item: string): string {
  const step = String(item).replace(/ /g, '_');

  return STEPS.includes(step) ? app.translator.trans('flarum-extension-manager.admin.run.steps.' + step, {}, true) : item;
}

/**
 * Where a run stopped, in one sentence: "It stopped during: Finishing up →
 * Updating Composer's records". Built from the phase and item the server
 * records, never from its log text. A run with no phase recorded (the queue
 * worker died, or it failed before the server kept one) shows the server's
 * own description, which it translated.
 */
function failedAt(run: Run): string {
  const phase = run.errorPhase;

  if (!phase) return app.translator.trans('flarum-extension-manager.admin.run.failed_at', { step: run.errorStep || '' }, true);

  const named = PHASES.includes(phase) ? app.translator.trans('flarum-extension-manager.admin.run.phases.' + phase, {}, true) : phase;

  return run.errorItem
    ? app.translator.trans('flarum-extension-manager.admin.run.failed_at_step', { phase: named, step: stepLabel(run.errorItem) }, true)
    : app.translator.trans('flarum-extension-manager.admin.run.failed_at', { step: named }, true);
}

export interface RunPanelAttrs extends ComponentAttrs {
  run: Run | null;
  driver: string | null;
  busy: boolean;
  stale: boolean;
  rollbackNote: string | null;
  onprogress: (data: StepPayload) => void;
  ondone: (run: Run | null) => void;
  onrollback: (data: RollbackPayload) => void;
  ondismiss: () => void;
}

/**
 * What is happening, while it happens: the phase, the item, every line of the
 * log, and which driver is doing the work.
 *
 * It never shows progress it has not been told about. When another driver holds
 * the run, it says so.
 */
export default class RunPanel extends Component<RunPanelAttrs> {
  /** Consecutive failed polls. A host hiccup is not a failed update. */
  protected misses = 0;
  protected polling = false;
  protected rollingBack = false;
  /** True once we have fallen back to reading progress instead of driving it. */
  protected watching = false;
  /** The HTTP status of the last failed drive, so the panel can be specific. */
  protected lastStatus: number | null = null;
  /** What the last failure means and what to do next — see runState.pollOutcome. */
  protected outcome = pollOutcome(null, 0);

  /** One alert for a run of failed polls, not one per poll. */
  protected pollAlert = alertOnce();

  /** Stopped trying after PAUSE_AFTER failures; Keep trying starts again. */
  protected paused = false;
  /** The forum answered "the new files are going in": seconds, not a failure. */
  protected swapping = false;
  protected stopping = false;
  /** The run Stop was pressed on: a pending stop never carries over to another. */
  protected stoppedRun: string | null = null;
  /** Consecutive failures to read progress (GET /state) too. */
  protected failedReads = 0;

  /** The run the loop is following, so a new one starts with a clean slate. */
  protected following: string | null = null;

  /** The run whose abandoned packages the live region has already announced. */
  protected abandonedSaid: string | null = null;

  oncreate(vnode: Mithril.VnodeDOM<RunPanelAttrs, this>) {
    super.oncreate(vnode);
    this.follow();
  }

  // A finished run keeps this panel mounted, so the next run arrives as a new attr, not a new component.
  onupdate(vnode: Mithril.VnodeDOM<RunPanelAttrs, this>) {
    super.onupdate(vnode);
    this.follow();
  }

  protected follow() {
    const run = this.attrs.run;

    if (run?.id && run.id !== this.following) {
      // A different run: the last one's failures say nothing about this one.
      this.following = run.id;
      this.misses = 0;
      this.failedReads = 0;
      this.watching = false;
      this.lastStatus = null;
      this.outcome = pollOutcome(null, 0);
      this.pollAlert.clear();
      this.paused = false;
      this.swapping = false;
    }

    this.stopping = stillStopping(this.stopping, this.stoppedRun, run);

    if (!this.rollingBack && !this.paused && shouldPoll(run, this.polling)) {
      this.poll();
    }
  }

  onremove() {
    // Stops the loop rescheduling itself once the page is gone.
    this.polling = false;
    this.pollAlert.clear();
  }

  /** Which extensions this run is for: the names, or the first few and a count. */
  target(packages: string[]): string {
    if (packages.length <= 3) return packages.join(', ');

    return app.translator.trans(
      'flarum-extension-manager.admin.run.target.more',
      { shown: packages.slice(0, 2).join(', '), count: packages.length - 2 },
      true
    );
  }

  abandoned(run: Run) {
    const abandoned = run.abandoned || [];

    // Undone, or put back after failing: the packages are gone again.
    if (!abandoned.length || run.state === 'rolled-back') return null;

    return (
      <Alert type="warning" dismissible={false} className="ExtensionManager-runNotice ExtensionManager-abandoned">
        <p>
          {app.translator.trans('flarum-extension-manager.admin.run.abandoned.' + (run.state === 'failed' ? 'intro_stopped' : 'intro'), {
            count: abandoned.length,
            mode: run.mode,
          })}
        </p>
        <ul>
          {abandoned.map((a) => (
            <li key={a.package}>
              {a.replacement
                ? app.translator.trans('flarum-extension-manager.admin.run.abandoned.replaced', {
                    package: <code>{a.package}</code>,
                    replacement: <code>{a.replacement}</code>,
                  })
                : app.translator.trans('flarum-extension-manager.admin.run.abandoned.no_replacement', { package: <code>{a.package}</code> })}
            </li>
          ))}
        </ul>
      </Alert>
    );
  }

  view() {
    const run = this.attrs.run;
    if (!run) return null;

    return (
      <div className={classList('ExtensionManager-run', { 'ExtensionManager-run--failed': run.state === 'failed' })}>
        {/*
         * What a screen reader hears, in one place. The visible text changes
         * all over the panel, and marking each piece live would read some of it
         * twice. Progress and the end of a run are polite; a failure is said
         * once, by the alert role on where it stopped.
         */}
        <div className="visually-hidden" role="status" aria-live="polite">
          {this.announcement(run)}
        </div>
        {keyedItems(this.items(run))}
      </div>
    );
  }

  items(run: Run): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const actions = this.actionItems(run);

    items.add('head', this.head(run), 80);

    if (!runIsOver(run)) {
      items.add('phases', this.phases(run), 70);
      items.add('progress', this.bar(run), 60);
    }

    items.add('abandoned', this.abandoned(run), 50);

    // A run can undo itself, so its reason is shown here too.
    if (run.state === 'failed' || (run.state === 'rolled-back' && run.error)) {
      items.add('error', <div className="ExtensionManager-error">{keyedItems(this.errorItems(run))}</div>, 40);
    }

    items.add('notices', keyedItems(this.noticeItems(run)), 30);

    if (!actions.isEmpty()) items.add('actions', <div className="ExtensionManager-runActions">{keyedItems(actions)}</div>, 20);

    // Keyed in its own fragment: the next run starts following again.
    items.add('log', [<RunLog key={run.id} lines={run.log || []} open={run.state === 'failed' || run.state === 'rolled-back'} />], 10);

    return items;
  }

  head(run: Run) {
    const target = this.target(run.packages || []);

    return (
      <div className="ExtensionManager-runHead">
        <div>
          <h3>{this.title(run, target)}</h3>
          {target && runIsOver(run) ? <div className="helpText">{target}</div> : null}
        </div>
        {this.attrs.driver && !runIsOver(run) ? <span className="helpText">{this.attrs.driver}</span> : null}
      </div>
    );
  }

  title(run: Run, target: string): Mithril.Children {
    if (run.state === 'done') return app.translator.trans('flarum-extension-manager.admin.run.done');
    if (run.state === 'rolled-back') return app.translator.trans('flarum-extension-manager.admin.run.rolled_back');
    if (run.state === 'failed') return app.translator.trans('flarum-extension-manager.admin.run.failed');
    if (!target) return app.translator.trans('flarum-extension-manager.admin.run.working');

    const mode = ['install', 'remove'].includes(run.mode) ? run.mode : 'update';

    return app.translator.trans('flarum-extension-manager.admin.run.target.' + mode, { packages: target });
  }

  errorItems(run: Run): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const failed = run.state === 'failed';

    items.add(
      'where',
      <div className="ExtensionManager-errorWhere" role={failed ? 'alert' : undefined}>
        {failedAt(run)}
      </div>,
      30
    );
    items.add('text', <pre className="ExtensionManager-errorText">{run.error}</pre>, 20);

    // Every move is journalled before it is made, so a half-finished run undoes like a complete one.
    if (failed && run.undoable !== false) {
      items.add(
        'undo',
        <Button className="Button" loading={this.rollingBack} onclick={() => this.confirmRollback(run)}>
          {app.translator.trans('flarum-extension-manager.admin.run.roll_back')}
        </Button>,
        10
      );
    }

    return items;
  }

  noticeItems(run: Run): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (this.attrs.rollbackNote) items.add('rollback', this.notice(this.attrs.rollbackNote), 60);

    if (run.undoRefused) items.add('undoRefused', this.notice(run.undoRefused, 'info'), 55);

    if (runIsOver(run)) return items;

    if (this.swapping) items.add('swapping', this.notice(app.translator.trans('flarum-extension-manager.admin.run.swapping_now'), 'info'), 50);

    if (this.paused) items.add('paused', this.pausedNotice(), 40);
    else if (this.misses > 2) items.add('unreachable', this.notice(this.unreachable()), 30);

    if (this.attrs.busy && !this.paused) {
      items.add('anotherDriver', this.notice(app.translator.trans('flarum-extension-manager.admin.run.another_driver')), 20);
    }

    if (this.attrs.stale) items.add('stale', this.notice(app.translator.trans('flarum-extension-manager.admin.run.nothing_moved')), 10);

    return items;
  }

  notice(content: Mithril.Children, type: 'info' | 'warning' = 'warning', controls?: Mithril.Children[]) {
    return (
      <Alert type={type} dismissible={false} className="ExtensionManager-runNotice" controls={controls}>
        {content}
      </Alert>
    );
  }

  pausedNotice() {
    return this.notice(
      app.translator.trans('flarum-extension-manager.admin.run.poll_paused', { count: this.misses }),
      'warning',
      alertControls(this.pausedControlItems())
    );
  }

  pausedControlItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'keepTrying',
      <Button className="Button Button--link" onclick={() => this.keepTrying()}>
        {app.translator.trans('flarum-extension-manager.admin.run.keep_trying')}
      </Button>
    );

    return items;
  }

  /** Says which problem: an expired session (400 or 401) needs a reload, and says nothing about the update. */
  unreachable(): Mithril.Children {
    const watching = this.watching ? 'yes' : 'no';

    return this.outcome.message === 'unauthorised'
      ? app.translator.trans('flarum-extension-manager.admin.run.cannot_drive', { watching })
      : app.translator.trans('flarum-extension-manager.admin.run.cannot_reach', { count: this.misses, watching });
  }

  /** On a finished run undoing is the last resort, so Dismiss leads and Undo is a quiet link. */
  actionItems(run: Run): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (canStop(run)) {
      items.add(
        'stop',
        <Button className="Button Button--link ExtensionManager-undo" loading={this.stopping} onclick={() => confirmStop(() => this.stop(run.id))}>
          {app.translator.trans('flarum-extension-manager.admin.run.stop')}
        </Button>,
        40
      );
    }

    if (!runIsOver(run)) return items;

    items.add(
      'dismiss',
      <Button className="Button" onclick={() => this.attrs.ondismiss()}>
        {app.translator.trans('flarum-extension-manager.admin.run.dismiss')}
      </Button>,
      30
    );

    if (run.state !== 'failed') {
      items.add(
        'reload',
        <Button
          className="Button Button--link ExtensionManager-undo"
          title={app.translator.trans('flarum-extension-manager.admin.run.reload_page_why', {}, true)}
          onclick={() => window.location.reload()}
        >
          {app.translator.trans('flarum-extension-manager.admin.run.reload_page')}
        </Button>,
        20
      );
    }

    if (run.state === 'done' && run.undoable !== false) {
      items.add(
        'undo',
        <Button className="Button Button--link ExtensionManager-undo" loading={this.rollingBack} onclick={() => this.confirmRollback(run)}>
          {app.translator.trans('flarum-extension-manager.admin.run.roll_back')}
        </Button>,
        10
      );
    }

    return items;
  }

  /** The live region's sentence: progress while running, the outcome once it ends, nothing for a failure (the alert says it). */
  announcement(run: Run): string {
    if (run.state === 'done') return app.translator.trans('flarum-extension-manager.admin.run.done', {}, true);
    if (run.state === 'rolled-back') return app.translator.trans('flarum-extension-manager.admin.run.rolled_back', {}, true);
    if (run.state === 'failed') return '';

    const news = this.abandonedNews(run);
    const progress = this.progress(run);

    return news && progress ? news + ' ' + progress : news || progress;
  }

  abandonedNews(run: Run): string {
    const count = (run.abandoned || []).length;

    if (!count || this.abandonedSaid === run.id) return '';

    this.abandonedSaid = run.id;

    return app.translator.trans('flarum-extension-manager.admin.run.abandoned.announce', { count, mode: run.mode }, true);
  }

  progress(run: Run): string {
    const total = (run.items || []).length;

    if (!total) return run.phase === 'plan' ? app.translator.trans('flarum-extension-manager.admin.run.working_out', {}, true) : '';

    return app.translator.trans(
      'flarum-extension-manager.admin.run.working_on',
      { item: stepLabel(run.items[Math.min(run.index, total - 1)]), index: Math.min(run.index + 1, total), total },
      true
    );
  }

  /** A removal downloads nothing, so it has no Downloading step. */
  shownPhases(run: Run): string[] {
    return run.mode === 'remove' ? PHASES.filter((p) => p !== 'fetch') : PHASES;
  }

  phases(run: Run) {
    const shown = this.shownPhases(run);
    // Where the run is, in the list as shown; a hidden phase counts as passed.
    const at = shown.indexOf(run.phase) === -1 ? shown.indexOf('apply') : shown.indexOf(run.phase);

    // How far through the current phase, which fills its own segment.
    const total = (run.items || []).length;
    const fill = total ? Math.round((Math.min(run.index, total) / total) * 100) : 0;

    return (
      <ol className="ExtensionManager-phases" aria-label={app.translator.trans('flarum-extension-manager.admin.run.phases_label', {}, true)}>
        {shown.map((p, i) => {
          const state = i < at ? 'done' : i === at ? 'now' : 'next';

          return (
            <li
              key={p}
              className={'ExtensionManager-phase is-' + state}
              aria-current={state === 'now' ? 'step' : undefined}
              style={state === 'now' ? { '--fill': fill + '%' } : undefined}
            >
              <span className="ExtensionManager-phaseMark" aria-hidden="true">
                {state === 'done' ? <Icon name="fas fa-check" /> : state === 'now' ? <Icon name="fas fa-circle-notch fa-spin" /> : i + 1}
              </span>
              <span className="ExtensionManager-phaseLabel">{app.translator.trans('flarum-extension-manager.admin.run.phases.' + p)}</span>
            </li>
          );
        })}
      </ol>
    );
  }

  bar(run: Run) {
    const total = (run.items || []).length;
    const item = total ? stepLabel(run.items[Math.min(run.index, total - 1)]) : null;

    return (
      <div className="ExtensionManager-progress">
        {/* Every phase starts with no items for a moment; only planning has a sentence for that. */}
        {total
          ? app.translator.trans('flarum-extension-manager.admin.run.working_on', { item, index: Math.min(run.index + 1, total), total })
          : run.phase === 'plan'
            ? app.translator.trans('flarum-extension-manager.admin.run.working_out')
            : null}
      </div>
    );
  }

  protected filesGoingIn(e: RequestError): boolean {
    return isSwappingAnswer(e?.status ?? null, errorPayload(e), e?.xhr?.getResponseHeader('X-Extension-Manager') ?? null);
  }

  /** "The new files are going in" is the update working, not a failure to alert about. */
  protected pollFailed(e: RequestError) {
    if (!this.filesGoingIn(e)) this.pollAlert.handler(e);
  }

  poll() {
    if (this.polling) return;
    this.polling = true;
    this.tick();
  }

  tick() {
    if (!this.polling) return;

    app
      .request<StepPayload>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/extension-manager/step',
        errorHandler: (e: RequestError) => this.pollFailed(e),
      })
      .then((data) => {
        this.misses = 0;
        this.swapping = false;
        this.pollAlert.clear();
        this.attrs.onprogress(data);

        if (data.idle) {
          this.polling = false;
          this.attrs.ondone(data.run);
          return;
        }

        m.redraw();
        setTimeout(() => this.tick(), 1500);
      })
      .catch((e: RequestError) => {
        /*
         * A failed poll is never a failed update, and this is the difference
         * between the two designs. The run's state is on disk; a 502 from a
         * host that cut the request means this one call did not land, and the
         * next one picks up where the last left off. Backing off keeps a
         * struggling host from being hammered while it recovers.
         */
        if (this.filesGoingIn(e)) {
          this.swapping = true;
          m.redraw();
          setTimeout(() => this.tick(), 1500);
          return;
        }

        this.swapping = false;
        this.misses++;
        this.lastStatus = e?.status ?? null;
        this.outcome = pollOutcome(this.lastStatus, this.misses, this.failedReads >= PAUSE_AFTER - 1);

        if (this.outcome.action === 'pause') {
          // Said on screen, with Keep trying: never "continuing" silently.
          this.polling = false;
          this.paused = true;
          m.redraw();
          return;
        }

        // /state can usually still be read when the POST fails, and the run may be moving.
        this.watch();
      });
  }

  /**
   * Read-only progress, for when we cannot drive.
   *
   * Keeps polling on the same backoff so a transient failure recovers into
   * driving again by itself.
   */
  protected watch() {
    app
      .request<Omit<StatePayload, 'host'>>({
        method: 'GET',
        url: app.forum.attribute('apiUrl') + '/extension-manager/state',
        // The host's report can be slow, and isn't read here.
        params: { host: 0 },
        errorHandler: (e: RequestError) => this.pollFailed(e),
      })
      .then((data) => {
        this.watching = true;
        this.failedReads = 0;

        if (data.run) {
          this.attrs.onprogress({ run: data.run, busy: true, stale: data.runIsStale });

          if (runIsOver(data.run)) {
            this.polling = false;
            // The run's outcome is on screen now, which says more than the alert.
            this.pollAlert.clear();
            this.attrs.ondone(data.run);
            m.redraw();

            return;
          }
        }

        m.redraw();
        setTimeout(() => this.tick(), this.outcome.delayMs);
      })
      .catch((e: RequestError) => {
        if (!this.filesGoingIn(e)) this.failedReads++;
        m.redraw();
        setTimeout(() => this.tick(), this.outcome.delayMs);
      });
  }

  keepTrying() {
    this.paused = false;
    this.misses = 0;
    this.failedReads = 0;
    this.outcome = pollOutcome(null, 0);
    this.poll();
  }

  stop(runId: string) {
    this.stopping = true;
    this.stoppedRun = runId;
    m.redraw();

    requestStop(runId)
      .then((data) => {
        // Late: the panel has moved on to another run, or already shows how this one ended.
        if (this.attrs.run?.id !== runId || runIsOver(this.attrs.run)) return;

        // "stopping": a step held the lock; the next one stops the run, and polling shows it.
        this.stopping = !!(data as { stopping?: boolean }).stopping && !runIsOver(data.run);
        this.attrs.onprogress(data);

        if (runIsOver(data.run)) {
          this.polling = false;
          this.attrs.ondone(data.run);
        }

        m.redraw();
      })
      .catch(() => {
        this.stopping = false;
        m.redraw();
      });
  }

  /** Undoing a run is asked for, finished or failed, and says whether the database goes back too. */
  confirmRollback(run: Run) {
    confirmRollback(run, () => this.rollback(run.id));
  }

  rollback(runId: string) {
    this.rollingBack = true;
    this.polling = false;
    m.redraw();

    requestRollback(runId)
      .then((data) => {
        this.rollingBack = false;
        this.attrs.onrollback(data);
        m.redraw();
      })
      .catch(() => {
        this.rollingBack = false;
        m.redraw();
      });
  }
}
