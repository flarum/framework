import app from 'flarum/admin/app';
import type { CompatPayload, CorePayload, CoreRow, Preflight, Verdict } from '../types';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import keyedItems from '../keyedItems';

interface CoreAttrs extends ComponentAttrs {
  starting: boolean;
  /** When the page's update check last ran; a new one means this panel asks again. */
  checkedAt: number | null;
  /*
   * Not `onupdate`: an attr named after a Mithril lifecycle hook is called by
   * Mithril, here on every redraw.
   */
  onbegin: (packages: string[]) => void;
  onnightly: () => void;
}

/** Asked in batches, because each one can cost an outbound call. */
const BATCH = 12;

const REPIN_COMMAND = 'php flarum extension-manager:update flarum/core --repin';

/**
 * Flarum itself: which version, and what updating it would do to each extension,
 * by name, before anything is pressed.
 *
 * The pre-flight arrives in two parts. What composer.lock can answer is instant;
 * the rest costs an HTTP call per extension, so it is asked for in batches.
 */
export default class CorePanel extends Component<CoreAttrs> {
  protected loading = true;
  protected current: string | null = null;
  protected newest: CorePayload['newest'] = null;
  protected preflight: Preflight | null = null;
  protected checking = false;
  protected failed = false;
  protected seenCheck: number | null = null;

  oninit(vnode: Mithril.Vnode<CoreAttrs, this>) {
    super.oninit(vnode);
    this.seenCheck = this.attrs.checkedAt;
    this.load();
  }

  // Asks again after every check, or this panel and the line above it could disagree.
  onupdate() {
    if (this.attrs.checkedAt === this.seenCheck) return;
    this.seenCheck = this.attrs.checkedAt;
    this.load();
  }

  view() {
    if (this.loading) return <LoadingIndicator />;

    return <div className="ExtensionManager-core">{keyedItems(this.items())}</div>;
  }

  items(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('head', this.head(), 50);

    if (this.failed) {
      items.add(
        'failed',
        <Alert type="error" dismissible={false}>
          {app.translator.trans('flarum-extension-manager.admin.updater.core.failed')}
        </Alert>,
        40
      );
    } else if (!this.newest) {
      items.add('current', <p className="helpText">{app.translator.trans('flarum-extension-manager.admin.updater.core.current')}</p>, 40);
    }

    if (this.newest) {
      items.add('summary', this.summary(), 30);
      items.add('extensions', this.rows(), 20);
    }

    items.add('nightly', this.nightly(), 10);

    return items;
  }

  head() {
    return (
      <div className="ExtensionManager-coreHead">
        <div>
          <h3>{app.translator.trans('flarum-extension-manager.admin.updater.flarum')}</h3>
          {this.current ? (
            <p className="helpText">{app.translator.trans('flarum-extension-manager.admin.updater.core.running', { version: this.current })}</p>
          ) : null}
        </div>
        {this.newest ? (
          <Button className="Button Button--primary" disabled={this.attrs.starting || !this.ready()} onclick={() => this.confirmUpdate()}>
            {app.translator.trans('flarum-extension-manager.admin.updater.core.update_to', { version: this.newest.to })}
          </Button>
        ) : null}
      </div>
    );
  }

  nightly() {
    return (
      <div className="ExtensionManager-coreNightly">
        <div className="helpText">
          <strong>{app.translator.trans('flarum-extension-manager.admin.updater.core.nightly.title')}</strong>{' '}
          {app.translator.trans('flarum-extension-manager.admin.updater.core.nightly.help')}
        </div>
        <Button className="Button" disabled={this.attrs.starting} onclick={() => this.confirmNightly()}>
          {app.translator.trans('flarum-extension-manager.admin.updater.core.nightly.button')}
        </Button>
      </div>
    );
  }

  /**
   * Whether the pre-flight has answered, and nothing it found blocks the update.
   *
   * A pre-flight that failed to load counts as not answered. Extensions that
   * could not be checked don't block: their rows say so.
   */
  ready(): boolean {
    const p = this.preflight;

    return !!p && !this.failed && !this.checking && (p.pending || []).length === 0 && this.blocked() === 0;
  }

  confirmUpdate() {
    const newest = this.newest;
    if (!newest) return;

    const packages = this.packagesToUpdate();

    app
      .confirm({
        title: app.translator.trans('flarum-extension-manager.admin.updater.core.confirm_title', { version: newest.to }),
        message: app.translator.trans('flarum-extension-manager.admin.updater.core.confirm', {
          from: this.current || newest.from,
          to: newest.to,
          count: packages.length - 1,
        }),
        details:
          packages.length > 1 ? (
            <ul>
              {packages.slice(1).map((name) => (
                <li key={name}>
                  <code>{name}</code>
                </li>
              ))}
            </ul>
          ) : null,
        confirmText: app.translator.trans('flarum-extension-manager.admin.extensions.update'),
      })
      .then((confirmed) => confirmed && this.attrs.onbegin(packages));
  }

  confirmNightly() {
    app
      .confirm({
        title: app.translator.trans('flarum-extension-manager.admin.updater.core.nightly.confirm_title'),
        message: app.translator.trans('flarum-extension-manager.admin.updater.core.nightly.confirm'),
        confirmText: app.translator.trans('flarum-extension-manager.admin.updater.core.nightly.button'),
      })
      .then((confirmed) => confirmed && this.attrs.onnightly());
  }

  summary() {
    const p = this.preflight;

    // Says why the button is not ready yet. A failed check has its own alert above.
    if (!p)
      return this.failed ? null : (
        <p className="helpText">
          {app.translator.trans('flarum-extension-manager.admin.updater.core.' + (this.newest?.conflict ? 'preflight' : 'check_first'), {
            version: this.newest?.to,
          })}
        </p>
      );

    const blocked = this.blocked();
    const held = p.verdicts.filter((r) => r.held).length;
    const updating = p.updating || 0;
    const pending = (p.pending || []).length;
    const overrides = p.overrides || [];

    return (
      <div className="ExtensionManager-coreSummary">
        {blocked > held ? (
          <Alert type="error" dismissible={false}>
            {app.translator.trans('flarum-extension-manager.admin.updater.core.blocked', { count: blocked - held, version: p.target })}
          </Alert>
        ) : null}
        {held > 0 ? (
          <Alert type="error" dismissible={false}>
            {app.translator.trans('flarum-extension-manager.admin.updater.core.blocked_held', { count: held, version: p.target })}{' '}
            {p.repin && p.verdicts.every((r) => r.state === 'ready' || (r.refused && r.to))
              ? app.translator.trans('flarum-extension-manager.admin.updater.core.held_repin', { command: this.repinCommand() })
              : null}
          </Alert>
        ) : null}
        {/* A replaced core class can break the forum whatever its extension's requirement says. A warning, not a block. */}
        {overrides.length ? (
          <Alert type="warning" dismissible={false} className="ExtensionManager-coreOverrides">
            {app.translator.trans('flarum-extension-manager.admin.updater.core.overrides', { count: overrides.length, version: p.target })}
            <ul>
              {overrides.map((o) => (
                <li>
                  <b>{o.package}</b>{' '}
                  {app.translator.trans('flarum-extension-manager.admin.updater.core.row_overrides', {
                    classes: <code>{o.classes.join(', ')}</code>,
                  })}
                </li>
              ))}
            </ul>
          </Alert>
        ) : null}
        {blocked > 0 || overrides.length || p.verdicts.some(this.refusedUnchecked) ? null : pending === 0 ? (
          <Alert type="success" dismissible={false}>
            {app.translator.trans('flarum-extension-manager.admin.updater.core.clear', { version: p.target })}
          </Alert>
        ) : null}

        {updating > 0 ? (
          <p className="helpText">{app.translator.trans('flarum-extension-manager.admin.updater.core.updating_too', { count: updating })}</p>
        ) : null}
        {pending > 0 ? (
          <p className="helpText">{app.translator.trans('flarum-extension-manager.admin.updater.core.checking', { count: pending })}</p>
        ) : null}
      </div>
    );
  }

  rows() {
    const rows: CoreRow[] = this.preflight?.verdicts || [];

    // Everything that is ready needs no attention, and can be most of the forum.
    const interesting = rows.filter((r) => r.state !== 'ready');

    if (interesting.length === 0) return null;

    return (
      <ul className="ExtensionManager-coreRows">
        {interesting.map((r) => (
          <li key={r.package} className={'ExtensionManager-coreRow is-' + r.state}>
            <code>{r.package}</code>
            <span className="ExtensionManager-coreState">{this.rowState(r)}</span>
          </li>
        ))}
      </ul>
    );
  }

  /** Each word on its own, because a line may also break after a hyphen, and `--repin` has two. */
  repinCommand() {
    return (
      <code className="ExtensionManager-command" dir="ltr">
        {REPIN_COMMAND.split(' ').map((word, i) => [i > 0 ? ' ' : null, <span>{word}</span>])}
      </code>
    );
  }

  /** Versions are isolated: in a right-to-left sentence, `<2.1.2` would read `2.1.2>`. */
  rowState(r: CoreRow): Mithril.Children {
    if (r.state === 'needs-update') {
      return app.translator.trans('flarum-extension-manager.admin.updater.core.row_updating', { version: <bdi>{r.to || '?'}</bdi> });
    }

    if (r.state !== 'blocked') return app.translator.trans('flarum-extension-manager.admin.updater.core.row_unknown');

    if (r.held) {
      return app.translator.trans('flarum-extension-manager.admin.updater.core.row_held', {
        requirement: <bdi>{r.held}</bdi>,
        versions: <bdi>{r.refused}</bdi>,
      });
    }

    return r.refused
      ? app.translator.trans('flarum-extension-manager.admin.updater.core.row_refused', { versions: <bdi>{r.refused}</bdi> })
      : app.translator.trans('flarum-extension-manager.admin.updater.core.row_blocked', { requires: <bdi>{r.requires || '?'}</bdi> });
  }

  blocked(): number {
    return this.preflight?.blocked || 0;
  }

  /**
   * Core and every extension that has to move with it, resolved together:
   * Composer would refuse core alone while the extensions still require the old one.
   */
  packagesToUpdate(): string[] {
    const rows: CoreRow[] = this.preflight?.verdicts || [];

    return ['flarum/core', ...rows.filter((r) => r.state === 'needs-update' || this.refusedUnchecked(r)).map((r) => r.package)];
  }

  /** One the newer Flarum refuses is updated with it, even when its releases could not be checked. */
  refusedUnchecked(r: CoreRow): boolean {
    return r.state === 'unknown' && !!r.refused;
  }

  load() {
    app
      .request<CorePayload>({ method: 'GET', url: app.forum.attribute('apiUrl') + '/extension-manager/core' })
      .then((data) => {
        this.failed = false;
        this.current = data.current;
        this.newest = data.newest || null;
        // A pre-flight belongs to the version it was run against.
        if (!this.newest || this.newest.to !== this.preflight?.target) this.preflight = null;
        this.loading = false;
        m.redraw();

        // Only worth a pre-flight when there is something to fly to.
        if (this.newest?.conflict) this.runPreflight(this.newest.to);
      })
      .catch(() => {
        this.loading = false;
        this.failed = true;
        m.redraw();
      });
  }

  runPreflight(target: string) {
    app
      .request<CorePayload>({
        method: 'GET',
        url: app.forum.attribute('apiUrl') + '/extension-manager/core?target=' + encodeURIComponent(target),
      })
      .then((data) => {
        this.preflight = data.preflight;
        m.redraw();

        const pending: string[] = this.preflight?.pending || [];
        if (pending.length) this.resolve(pending, target);
      })
      .catch(() => {
        this.failed = true;
        m.redraw();
      });
  }

  /** One batch at a time, so no single request can cause a burst of outbound calls. */
  resolve(pending: string[], target: string) {
    if (pending.length === 0) {
      this.checking = false;
      m.redraw();
      return;
    }

    this.checking = true;
    const batch = pending.slice(0, BATCH);
    const rest = pending.slice(BATCH);

    app
      .request<CompatPayload>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/extension-manager/discover/compat',
        body: { packages: batch, core: target },
      })
      .then((data) => {
        this.applyVerdicts(data.verdicts || {});
        if (this.preflight) this.preflight.pending = rest;
        m.redraw();
        this.resolve(rest, target);
      })
      .catch(() => {
        // The rows already answered stay: they are still true.
        this.checking = false;
        if (this.preflight) this.preflight.pending = [];
        m.redraw();
      });
  }

  applyVerdicts(verdicts: Record<string, Verdict>) {
    const preflight = this.preflight;
    if (!preflight) return;

    const rows = preflight.verdicts || [];

    rows.forEach((r) => {
      const v = verdicts[r.package];
      if (!v) return;

      if (v.compatible === true) {
        r.state = 'needs-update';
        r.to = v.version;
      } else if (v.compatible === false) {
        r.state = 'blocked';
        r.requires = v.requires || r.requires;
      }
      // null stays unknown — not on Packagist is not the same as incompatible.
    });

    const order: Record<string, number> = { blocked: 0, unknown: 1, 'needs-update': 2, ready: 3 };
    rows.sort((a, b) => order[a.state] - order[b.state] || a.package.localeCompare(b.package));

    preflight.blocked = rows.filter((r) => r.state === 'blocked').length;
    preflight.updating = rows.filter((r) => r.state === 'needs-update').length;
  }
}
