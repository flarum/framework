import app from 'flarum/admin/app';
import AlertWidget from 'flarum/admin/components/AlertWidget';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Link from 'flarum/common/components/Link';
import humanTime from 'flarum/common/helpers/humanTime';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import alertControls from '../alertControls';
import type { PendingUpdate, PendingUpdatesPayload } from '../types';

/** A forum far behind needs the page, not every name in an alert. */
const NAMED = 4;

/**
 * Tells an admin, on the dashboard, what has a newer version.
 *
 * The wording is careful: the check knows a newer version exists, not that it
 * will install beside everything else on the forum.
 */
export default class UpdateBanner extends Component {
  protected updates: PendingUpdatesPayload | null = null;
  protected dismissed = false;

  oninit(vnode: Mithril.Vnode<ComponentAttrs, this>) {
    super.oninit(vnode);

    app
      .request<PendingUpdatesPayload>({
        method: 'GET',
        url: app.forum.attribute('apiUrl') + '/extension-manager/updates',
        // The dashboard is for other things too: no alert, rather than an error about this one.
        errorHandler: () => {},
      })
      .then((data) => {
        this.updates = data;
        this.dismissed = this.wasDismissed();
        m.redraw();
      })
      .catch(() => {});
  }

  view() {
    const updates = this.updates;

    if (!updates?.available.length || this.dismissed) return null;

    return (
      <AlertWidget
        className="ExtensionManager-updates"
        alert={{
          type: 'info',
          icon: 'fas fa-circle-up',
          title: app.translator.trans('flarum-extension-manager.admin.updater.banner.title', { count: updates.available.length }),
          controls: alertControls(this.controlItems()),
          ondismiss: () => this.dismiss(),
        }}
      >
        {this.names(updates.available)}
        {app.translator.trans('flarum-extension-manager.admin.updater.banner.details', {
          checked: updates.checkedAt ? 'yes' : 'no',
          when: updates.checkedAt ? humanTime(new Date(updates.checkedAt * 1000)) : '',
          uncheckable: updates.uncheckable,
        })}
      </AlertWidget>
    );
  }

  controlItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'open',
      <Link className="Button Button--link" href={app.route('extension', { id: 'flarum-extension-manager', tab: 'installed' })}>
        {app.translator.trans('flarum-extension-manager.admin.updater.banner.open')}
      </Link>
    );

    return items;
  }

  names(available: PendingUpdate[]) {
    const rest = available.length - NAMED;

    return (
      <ul className="ExtensionManager-updates-list">
        {available.slice(0, NAMED).map((update) => (
          <li>
            <strong>{update.name}</strong> {update.from && update.to ? <bdi>{`${update.from} → ${update.to}`}</bdi> : null}
          </li>
        ))}
        {rest > 0 ? <li>{app.translator.trans('flarum-extension-manager.admin.updater.banner.more', { count: rest })}</li> : null}
      </ul>
    );
  }

  /** Remembered against these packages, so the next one to fall behind is still announced. */
  protected key(): string {
    const packages = (this.updates?.available || []).map((update) => update.package);

    return 'extension-manager.dismissed.' + packages.sort().join(',');
  }

  protected wasDismissed(): boolean {
    try {
      return localStorage.getItem(this.key()) === '1';
    } catch {
      return false;
    }
  }

  protected dismiss() {
    this.dismissed = true;

    try {
      localStorage.setItem(this.key(), '1');
    } catch {
      // Storage is blocked: it comes back on the next visit.
    }
  }
}
