import app from 'flarum/admin/app';
import SettingsSection from 'flarum/admin/components/SettingsSection';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Alert from 'flarum/common/components/Alert';
import Button from 'flarum/common/components/Button';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import humanTime from 'flarum/common/helpers/humanTime';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import { alertError, serverMessage } from '../errors';
import keyedItems from '../keyedItems';
import type { TrashPayload } from '../types';

type TrashAction = 'settings' | 'prune';

/** A size in the forum's locale, with the locale's own unit names: 1.5 MB, or 1,5 Mo in French. */
function human(bytes: number): string {
  const units: [string, number][] = [
    ['gigabyte', 1 << 30],
    ['megabyte', 1 << 20],
    ['kilobyte', 1 << 10],
    ['byte', 1],
  ];
  const [unit, size] = units.find(([, size]) => bytes >= size) || units[units.length - 1];

  // Bytes in full ("0 bytes"): the short form is "byte" for every count in English.
  const unitDisplay = unit === 'byte' ? 'long' : 'short';

  return new Intl.NumberFormat(app.data.locale, { style: 'unit', unit, unitDisplay, maximumFractionDigits: 1 }).format(bytes / size);
}

/**
 * The rollback copies: how much room they take, how long they are kept, and a
 * button to tidy them now.
 *
 * The confirmation quotes what the server worked out, and the server works it
 * out again when it prunes: the browser never sends a list of what to remove.
 */
export default class TrashPanel extends Component {
  protected loading = true;
  /** The change waiting for the server. */
  protected busy: TrashAction | null = null;
  protected data: TrashPayload | null = null;
  /** Why the copies could not be read at all, when they could not. */
  protected loadError: string | null = null;

  protected keepDays = '';
  protected keepRuns = '';

  oninit(vnode: Mithril.Vnode<ComponentAttrs, this>) {
    super.oninit(vnode);
    this.load();
  }

  view() {
    if (this.loading) return <LoadingIndicator />;

    if (!this.data) {
      return (
        <Alert type="error" dismissible={false} className="ExtensionManager-alert">
          {this.loadError || app.translator.trans('flarum-extension-manager.admin.trash.failed')}
        </Alert>
      );
    }

    return (
      <SettingsSection
        className="ExtensionManager-trash"
        id="extension-manager-trash"
        label={app.translator.trans('flarum-extension-manager.admin.trash.title')}
        description={app.translator.trans('flarum-extension-manager.admin.trash.help')}
      >
        {keyedItems(this.items(this.data))}
      </SettingsSection>
    );
  }

  items(d: TrashPayload): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('stats', <dl className="ExtensionManager-trashStats">{keyedItems(this.statItems(d))}</dl>, 40);
    items.add('settings', this.settings(), 30);
    items.add(
      'rule',
      <p className="helpText">
        {app.translator.trans('flarum-extension-manager.admin.trash.rule', { days: d.settings.keepDays, runs: d.settings.keepRuns })}
      </p>,
      20
    );
    items.add('prune', this.pruneButton(d), 10);

    return items;
  }

  statItems(d: TrashPayload): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const last = d.lastPrune;

    items.add(
      'size',
      this.stat(
        app.translator.trans('flarum-extension-manager.admin.trash.size'),
        app.translator.trans('flarum-extension-manager.admin.trash.size_value', {
          size: human(d.trashBytes || 0),
          count: d.trashCount,
          files: d.trashFiles,
        })
      ),
      30
    );
    items.add(
      'freeable',
      this.stat(
        app.translator.trans('flarum-extension-manager.admin.trash.freeable'),
        d.removeCount > 0
          ? app.translator.trans('flarum-extension-manager.admin.trash.freeable_value', {
              size: human(d.removeBytes),
              count: d.removeCount,
              files: d.removeFiles,
            })
          : app.translator.trans('flarum-extension-manager.admin.trash.freeable_none')
      ),
      20
    );
    items.add(
      'last',
      this.stat(
        app.translator.trans('flarum-extension-manager.admin.trash.last'),
        last
          ? app.translator.trans('flarum-extension-manager.admin.trash.last_value', {
              when: humanTime(new Date(last.at * 1000)),
              count: last.removed,
              size: human(last.freed || 0),
            })
          : app.translator.trans('flarum-extension-manager.admin.trash.last_never')
      ),
      10
    );

    return items;
  }

  stat(label: Mithril.Children, value: Mithril.Children) {
    return (
      <div>
        <dt>{label}</dt>
        <dd>{value}</dd>
      </div>
    );
  }

  settings() {
    return (
      <form
        className="ExtensionManager-trashForm"
        onsubmit={(e: Event) => {
          e.preventDefault();
          this.saveSettings();
        }}
      >
        {keyedItems(this.settingItems())}
      </form>
    );
  }

  settingItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'keepDays',
      <label className="ExtensionManager-trashField">
        <span>{app.translator.trans('flarum-extension-manager.admin.trash.keep_days')}</span>
        <input
          className="FormControl"
          type="number"
          min="0"
          max="3650"
          value={this.keepDays}
          oninput={(e: InputEvent) => (this.keepDays = (e.target as HTMLInputElement).value)}
        />
        <span>{app.translator.trans('flarum-extension-manager.admin.trash.days', { count: Number(this.keepDays) })}</span>
      </label>,
      30
    );
    items.add(
      'keepRuns',
      <label className="ExtensionManager-trashField">
        <span>{app.translator.trans('flarum-extension-manager.admin.trash.keep_runs')}</span>
        <input
          className="FormControl"
          type="number"
          min="0"
          max="1000"
          value={this.keepRuns}
          oninput={(e: InputEvent) => (this.keepRuns = (e.target as HTMLInputElement).value)}
        />
        <span>{app.translator.trans('flarum-extension-manager.admin.trash.runs', { count: Number(this.keepRuns) })}</span>
      </label>,
      20
    );
    items.add(
      'save',
      <Button className="Button Button--primary" type="submit" loading={this.busy === 'settings'} disabled={this.busy === 'prune'}>
        {app.translator.trans('flarum-extension-manager.admin.actions.save')}
      </Button>,
      10
    );

    return items;
  }

  saveSettings() {
    this.send(
      { action: 'settings', keepDays: this.keepDays, keepRuns: this.keepRuns },
      app.translator.trans('flarum-extension-manager.admin.trash.saved', {}, true)
    );
  }

  pruneButton(d: TrashPayload) {
    return (
      <div>
        <Button
          className="Button"
          icon="fas fa-broom"
          loading={this.busy === 'prune'}
          disabled={this.busy === 'settings' || d.removeCount === 0}
          onclick={() => this.confirmPrune(d)}
        >
          {app.translator.trans('flarum-extension-manager.admin.trash.prune')}
        </Button>
      </div>
    );
  }

  confirmPrune(d: TrashPayload) {
    app
      .confirm({
        title: app.translator.trans('flarum-extension-manager.admin.trash.confirm_title', { count: d.removeCount, size: human(d.removeBytes) }),
        message: app.translator.trans('flarum-extension-manager.admin.trash.confirm', { count: d.removeCount, size: human(d.removeBytes) }),
        confirmText: app.translator.trans('flarum-extension-manager.admin.extensions.remove'),
        danger: true,
      })
      .then((confirmed) => confirmed && this.send({ action: 'prune' }));
  }

  load() {
    app
      .request<TrashPayload>({ method: 'GET', url: app.forum.attribute('apiUrl') + '/extension-manager/trash', errorHandler: () => {} })
      .then((data) => this.show(data))
      .catch((e) => {
        this.loading = false;
        this.loadError = serverMessage(e);
        m.redraw();
      });
  }

  /** A change: its outcome is announced through Flarum's alerts, and a refusal in the server's own words. */
  send(body: { action: TrashAction } & Record<string, string>, doneText?: string) {
    if (this.busy) return;

    this.busy = body.action;
    m.redraw();

    app
      .request<TrashPayload>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/extension-manager/trash',
        body,
        // A refusal here names the run it is protecting.
        errorHandler: alertError('flarum-extension-manager.admin.trash.failed'),
      })
      .then((data) => {
        this.show(data);

        if (data.pruned) {
          app.alerts.show(
            { type: 'success' },
            app.translator.trans('flarum-extension-manager.admin.trash.done', { count: data.pruned.removed, size: human(data.pruned.freed || 0) })
          );
        } else if (doneText) {
          app.alerts.show({ type: 'success' }, doneText);
        }
      })
      .catch(() => {
        this.busy = null;
        m.redraw();
      });
  }

  protected show(data: TrashPayload) {
    this.data = data;
    this.keepDays = String(data.settings.keepDays);
    this.keepRuns = String(data.settings.keepRuns);
    this.loading = false;
    this.busy = null;
    m.redraw();
  }
}
