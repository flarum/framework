import app from 'flarum/admin/app';
import apiUrl from '../apiUrl';
import { alertOnce, errorPayload } from '../errors';
import { confirmRollback, requestRollback } from '../rollback';
import { canStop, isSwappingAnswer, pollOutcome, runIsOver, shouldPoll, stillStopping } from '../runState';
import { confirmStop, requestStop } from '../stopRun';
import type { RollbackPayload, Run, StatePayload, StepPayload } from '../types';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import type RequestError from 'flarum/common/utils/RequestError';
import type Mithril from 'mithril';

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
 * What is happening, while it happens.
 *
 * This panel is the product. An update that works but shows a spinner is the
 * thing being replaced — the complaint that started all of this was not "it
 * failed", it was "the status has been showing running for a while and I don't
 * know what is going on". So every piece of state the server knows is on screen:
 * which phase, which item of how many, every line of the log, how long since
 * anything moved, and which driver is turning the handle.
 *
 * It also never advertises progress it has not been told about. When a poll
 * comes back saying another driver holds the run, that is shown as exactly that
 * rather than as a stalled bar.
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
  /** The run Stop was pressed on: a pending "Stopping…" never carries over to another. */
  protected stoppedRun: string | null = null;
  /** Whether reading progress (GET /state) is failing too. */
  protected readsFailing = false;

  /** The run the loop is following, so a new one starts with a clean slate. */
  protected following: string | null = null;

  /** The run whose abandoned packages the live region has already announced. */
  protected abandonedSaid: string | null = null;

  oncreate(vnode: Mithril.VnodeDOM<RunPanelAttrs, this>) {
    super.oncreate(vnode);
    this.follow();
  }

  /*
   * Checked after every redraw, not only on creation. A finished run keeps
   * this panel mounted, so the next Update arrives as a new `run` attr on the
   * SAME component — and when polling only began in oncreate, nothing polled
   * that run at all. See runState.shouldPoll.
   */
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

    const failed = run.state === 'failed';
    const done = run.state === 'done';
    const rolled = run.state === 'rolled-back';
    const mode = ['install', 'remove'].includes(run.mode) ? run.mode : 'update';
    const target = this.target(run.packages || []);

    return (
      <div className={'ExtensionManager-run' + (failed ? ' ExtensionManager-run--failed' : '')}>
        {/*
         * What a screen reader hears, in one place. The visible text changes
         * all over the panel, and marking each piece live would read some of it
         * twice. Progress and the end of a run are polite; a failure is said
         * once, by the alert role on where it stopped.
         */}
        <div className="visually-hidden" role="status" aria-live="polite">
          {this.announcement(run)}
        </div>
        <div className="ExtensionManager-runHead">
          <div>
            <h3>
              {done
                ? app.translator.trans('flarum-extension-manager.admin.run.done')
                : rolled
                  ? app.translator.trans('flarum-extension-manager.admin.run.rolled_back')
                  : failed
                    ? app.translator.trans('flarum-extension-manager.admin.run.failed')
                    : target
                      ? app.translator.trans('flarum-extension-manager.admin.run.target.' + mode, { packages: target })
                      : app.translator.trans('flarum-extension-manager.admin.run.working')}
            </h3>
            {target && (done || failed || rolled) ? <div className="ExtensionManager-runTarget">{target}</div> : null}
          </div>
          {this.attrs.driver && !runIsOver(run) ? <span className="ExtensionManager-driver">{this.attrs.driver}</span> : null}
        </div>

        {!done && !failed && !rolled ? this.phases(run) : null}
        {!done && !failed && !rolled ? this.bar(run) : null}

        {this.abandoned(run)}

        {failed ? (
          <div className="ExtensionManager-error">
            <div className="ExtensionManager-errorWhere" role="alert">
              {failedAt(run)}
            </div>
            <pre className="ExtensionManager-errorText">{run.error}</pre>
            {/*
             * Offered on a FAILURE, not just on a finished run. The journal
             * records each move before it is made, so a half-finished apply is
             * exactly as reversible as a complete one — and this is the moment
             * somebody most needs to know that.
             */}
            {run.undoable !== false ? (
              <Button className="Button" disabled={this.rollingBack} onclick={() => this.confirmRollback(run)}>
                {this.rollingBack
                  ? app.translator.trans('flarum-extension-manager.admin.run.rolling_back')
                  : app.translator.trans('flarum-extension-manager.admin.run.roll_back')}
              </Button>
            ) : null}
          </div>
        ) : null}

        {/*
         * A rolled-back run shows its reason too, and this used to be the
         * one state that did not.
         *
         * When the admin pressed the button they knew why. Now a run can undo
         * ITSELF — the site stopped answering and it put everything back — and
         * "Rolled back" on its own leaves them with a forum that works, an
         * update that vanished, and no idea which of the two is the problem.
         * The sentence names the extension and the line.
         *
         * No Roll back button here: the tree is already correct, and offering
         * to undo it again is the first thing a worried admin would press.
         */}
        {rolled && run.error ? (
          <div className="ExtensionManager-error">
            <div className="ExtensionManager-errorWhere">{failedAt(run)}</div>
            <pre className="ExtensionManager-errorText">{run.error}</pre>
          </div>
        ) : null}

        {this.attrs.rollbackNote ? (
          <Alert type="warning" dismissible={false} className="ExtensionManager-runNotice">
            {this.attrs.rollbackNote}
          </Alert>
        ) : null}

        {this.swapping && !done && !failed && !rolled ? (
          <Alert type="info" dismissible={false} className="ExtensionManager-runNotice">
            {app.translator.trans('flarum-extension-manager.admin.run.swapping_now')}
          </Alert>
        ) : null}

        {this.paused && !done && !failed && !rolled ? (
          <Alert
            type="warning"
            dismissible={false}
            className="ExtensionManager-runNotice"
            controls={[
              <Button className="Button Button--link" onclick={() => this.keepTrying()}>
                {app.translator.trans('flarum-extension-manager.admin.run.keep_trying')}
              </Button>,
            ]}
          >
            {app.translator.trans('flarum-extension-manager.admin.run.poll_paused', { count: this.misses })}
          </Alert>
        ) : null}

        {this.misses > 2 && !this.paused && !done && !failed && !rolled ? (
          <Alert type="warning" dismissible={false} className="ExtensionManager-runNotice">
            {/*
             * Says WHICH problem. A 400 or 401 here is an expired session —
             * the update is fine and a reload fixes the screen — and telling
             * somebody "nothing has moved" instead sends them looking at the
             * update.
             */}
            {this.outcome.message === 'unauthorised'
              ? app.translator.trans('flarum-extension-manager.admin.run.cannot_drive', { watching: this.watching ? 'yes' : 'no' })
              : app.translator.trans('flarum-extension-manager.admin.run.cannot_reach', {
                  count: this.misses,
                  watching: this.watching ? 'yes' : 'no',
                })}
          </Alert>
        ) : null}

        {this.attrs.busy && !this.paused && !done && !failed && !rolled ? (
          <Alert type="warning" dismissible={false} className="ExtensionManager-runNotice">
            {app.translator.trans('flarum-extension-manager.admin.run.another_driver')}
          </Alert>
        ) : null}

        {/*
         * Every one of these is silenced once the run has ended. "Nothing
         * has moved for a couple of minutes" is true of a failed run and
         * useless — it points somebody at a stall when the panel above already
         * says exactly what went wrong.
         */}
        {this.attrs.stale && !done && !failed && !rolled ? (
          <Alert type="warning" dismissible={false} className="ExtensionManager-runNotice">
            {app.translator.trans('flarum-extension-manager.admin.run.nothing_moved')}
          </Alert>
        ) : null}

        {canStop(run) ? (
          <div className="ExtensionManager-runActions">
            <Button
              className="Button Button--link ExtensionManager-undo"
              disabled={this.stopping}
              onclick={() => confirmStop(() => this.stop(run.id))}
            >
              {this.stopping
                ? app.translator.trans('flarum-extension-manager.admin.run.stopping')
                : app.translator.trans('flarum-extension-manager.admin.run.stop')}
            </Button>
          </div>
        ) : null}

        {/*
         * A FINISHED update can be undone too, and the screen used to
         * offer that only on a failure. The endpoint, the journal and the
         * trash all exist for exactly this — "it worked, and I wish it had
         * not" is the rollback people actually need — so a button that only
         * appears when something broke left the feature unreachable.
         *
         * But on a finished run it is the last resort, not the next step:
         * Dismiss leads, and Undo is a quiet link after it. "Put everything
         * back" sat first, as a full button, and read to a tester like a
         * cleanup of leftover files (ClaudiusH, 2026-10-07).
         */}
        {done || rolled || failed ? (
          <div className="ExtensionManager-runActions">
            <Button className="Button" onclick={() => this.attrs.ondismiss()}>
              {app.translator.trans('flarum-extension-manager.admin.run.dismiss')}
            </Button>
            {/* The page still holds each changed extension's old admin code and
                version until it reloads (ClaudiusH). */}
            {done || rolled ? (
              <Button
                className="Button Button--link ExtensionManager-undo"
                title={app.translator.trans('flarum-extension-manager.admin.run.reload_page_why', {}, true)}
                onclick={() => window.location.reload()}
              >
                {app.translator.trans('flarum-extension-manager.admin.run.reload_page')}
              </Button>
            ) : null}
            {done && run.undoable !== false ? (
              <Button className="Button Button--link ExtensionManager-undo" disabled={this.rollingBack} onclick={() => this.confirmRollback(run)}>
                {this.rollingBack
                  ? app.translator.trans('flarum-extension-manager.admin.run.rolling_back')
                  : app.translator.trans('flarum-extension-manager.admin.run.roll_back')}
              </Button>
            ) : null}
          </div>
        ) : null}

        {/*
         * The step-by-step log, for the curious: the phases and the bar above
         * already say what is happening (ClaudiusH, 2026-10-09). Open on a
         * failure, where it is the evidence.
         */}
        <details className="ExtensionManager-details" open={failed || rolled}>
          <summary>{app.translator.trans('flarum-extension-manager.admin.run.details')}</summary>
          <ol className="ExtensionManager-log">
            {(run.log || []).map((line, i) => (
              <li key={i}>{line}</li>
            ))}
          </ol>
        </details>
      </div>
    );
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

  /**
   * A removal only takes things away (it resolves with
   * `--no-update-with-dependencies`), so it has no Downloading step. Shown and
   * then skipped, it read as something that had gone wrong (ClaudiusH,
   * 2026-10-13).
   */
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

    /*
     * One bar in sections, not a row of pills. Pills read as tags or tabs
     * (ClaudiusH); a tracker whose sections complete says where the run is and
     * how much is left. The current section fills as its steps finish, which
     * replaces the separate thin bar that used to sit under it.
     */
    return (
      <ol className="ExtensionManager-phases" aria-label={app.translator.trans('flarum-extension-manager.admin.run.phases_label', {}, true)}>
        {shown.map((p, i) => {
          const state = i < at ? 'done' : i === at ? 'now' : 'next';

          return (
            <li
              key={p}
              className={'ExtensionManager-phase is-' + state}
              aria-current={state === 'now' ? 'step' : undefined}
              style={state === 'now' ? { '--mw-fill': fill + '%' } : undefined}
            >
              <span className="ExtensionManager-phaseMark" aria-hidden="true">
                {state === 'done' ? <i className="fas fa-check" /> : state === 'now' ? <i className="fas fa-circle-notch fa-spin" /> : i + 1}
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
        {/*
         * The item's own name, not "step 3 of 7". A package name tells you
         * what is being touched right now; a number tells you nothing you can
         * act on if it stops.
         */}
        <div className="ExtensionManager-progressText">
          {/*
           * "Asking Composer what this involves" is the PLAN phase's
           * sentence. Every phase starts with no items for a moment, and it
           * used to say that during the download, the swap and the finish too.
           */}
          {total
            ? app.translator.trans('flarum-extension-manager.admin.run.working_on', { item, index: Math.min(run.index + 1, total), total })
            : run.phase === 'plan'
              ? app.translator.trans('flarum-extension-manager.admin.run.working_out')
              : null}
        </div>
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
        url: apiUrl() + '/extension-manager/step',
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
        this.outcome = pollOutcome(this.lastStatus, this.misses, this.readsFailing);

        if (this.outcome.action === 'pause') {
          // Said on screen, with Keep trying: never "continuing" silently.
          this.polling = false;
          this.paused = true;
          m.redraw();
          return;
        }

        /*
         * Driving the run and WATCHING it are two different jobs, and only
         * one of them is this panel's reason to exist.
         *
         * /extension-manager/step is a POST that does an item. When
         * it fails — an expired session, a proxy that strips the write, a host
         * that 502s under a Composer install — the panel used to show nothing
         * at all, frozen on whatever it had when it mounted, while the queue
         * worker carried the update to completion behind it. Ernest watched
         * exactly that happen twice: "it stayed on the first step the whole
         * time", on a run that had in fact finished.
         *
         * /extension-manager/state is a GET that does no item of the run. So when we
         * cannot drive, we watch. The run still moves, and the screen says so.
         */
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
      .request<StatePayload>({ method: 'GET', url: apiUrl() + '/extension-manager/state', errorHandler: (e: RequestError) => this.pollFailed(e) })
      .then((data) => {
        this.watching = true;
        this.readsFailing = false;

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
      .catch(() => {
        // Both endpoints unreachable. Now it really is a connectivity problem.
        this.readsFailing = true;
        m.redraw();
        setTimeout(() => this.tick(), this.outcome.delayMs);
      });
  }

  keepTrying() {
    this.paused = false;
    this.misses = 0;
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
