import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import Icon from 'flarum/common/components/Icon';
import Link from 'flarum/common/components/Link';
import Placeholder from 'flarum/common/components/Placeholder';
import humanTime from 'flarum/common/helpers/humanTime';
import classList from 'flarum/common/utils/classList';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import keyedItems from '../keyedItems';
import { cardOffers, sortForGrid } from '../runState';
import type { Installed, RunMode, Updates } from '../types';
import CorePanel from './CorePanel';

type CheckAge = 'fresh' | 'recent' | 'overdue';

export interface InstalledFilter {
  label: Mithril.Children;
  matches: (entry: Installed) => boolean;
  empty?: Mithril.Children;
}

export interface InstalledTabAttrs extends ComponentAttrs {
  activeFilter: string;
  onfilter: (filter: string) => void;
  installed: Installed[];
  updates: Updates;
  checking: boolean;
  /** Whether a run is being started, so nothing else can be. */
  starting: boolean;
  oncheck: () => void;
  onstart: (packages: string[], mode?: RunMode, repin?: boolean, nightly?: boolean) => void;
}

export default class InstalledTab extends Component<InstalledTabAttrs> {
  view() {
    return keyedItems(this.items());
  }

  items(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('check', this.checkLine(), 40);
    items.add('core', this.core(), 30);

    if (this.updatable(this.filtered()).length) items.add('updateAll', this.updateAll(), 20);

    items.add('filter', this.libraryFilter(), 15);
    items.add('extensions', this.grid(), 10);

    return items;
  }

  core(): Mithril.Children {
    return (
      <CorePanel
        starting={this.attrs.starting}
        checkedAt={this.attrs.updates.checkedAt ?? null}
        onbegin={(packages: string[]) => this.attrs.onstart(packages)}
        onnightly={() => this.attrs.onstart(['flarum/core'], 'update', false, true)}
      />
    );
  }

  updatable(packages = this.attrs.installed): Installed[] {
    return packages.filter((entry) => cardOffers(entry).update);
  }

  coreHasUpdate(): boolean {
    return !!this.attrs.updates.available?.['flarum/core'];
  }

  checkLine() {
    const age = this.checkAge();
    const checkedAt = this.attrs.updates.checkedAt;

    return (
      <div className="ExtensionManager-checkline">
        <div>
          {age === 'overdue' ? <strong>{app.translator.trans('flarum-extension-manager.admin.updater.check_overdue')}</strong> : null}
          {checkedAt ? (
            <p className="helpText">
              {app.translator.trans('flarum-extension-manager.admin.updater.check_line', {
                summary: this.checkSummary(this.updatable().length),
                when: humanTime(new Date(checkedAt * 1000)),
                uncheckable: (this.attrs.updates.uncheckable || []).length,
                tracking: (this.attrs.updates.tracking || []).length,
              })}
            </p>
          ) : null}
        </div>
        {this.checkButton(age)}
      </div>
    );
  }

  checkSummary(n: number): string {
    const core = this.coreHasUpdate();
    const key = n === 0 ? (core ? 'core_newer' : 'up_to_date') : core ? 'some_newer_and_core' : 'some_newer';

    return app.translator.trans('flarum-extension-manager.admin.updater.' + key, { count: n }, true);
  }

  /** How hard to ask for a new check: more than a week old, or never, gets the prompt and a primary button. */
  checkAge(): CheckAge {
    const at = this.attrs.updates.checkedAt;
    if (!at) return 'overdue';

    const days = (Date.now() / 1000 - at) / 86400;

    return days < 1 ? 'fresh' : days <= 7 ? 'recent' : 'overdue';
  }

  checkButton(age: CheckAge) {
    return (
      <Button
        className={classList('Button', { 'Button--primary': age === 'overdue' })}
        loading={this.attrs.checking}
        onclick={() => this.attrs.oncheck()}
      >
        {age === 'fresh'
          ? app.translator.trans('flarum-extension-manager.admin.updater.check_now')
          : app.translator.trans('flarum-extension-manager.admin.updater.check_for_updates')}
      </Button>
    );
  }

  /** All in one run: two new versions can be impossible to install side by side, and only resolving them together finds out. */
  updateAll() {
    const updatable = this.updatable(this.filtered());
    const names = updatable.map((e) => e.package);

    // Pinned ones need their requirement changed, which is asked for first.
    const pinned = updatable.filter((e) => cardOffers(e).repin);

    return (
      <div className="ExtensionManager-updateAll">
        <Button
          className="Button Button--primary"
          loading={this.attrs.starting}
          onclick={() => (pinned.length ? this.confirmRepin(pinned, names) : this.attrs.onstart(names))}
        >
          {names.length === 1
            ? app.translator.trans('flarum-extension-manager.admin.extensions.update_one', { name: updatable[0].name })
            : app.translator.trans('flarum-extension-manager.admin.updater.update_all', { count: names.length })}
        </Button>
      </div>
    );
  }

  /** The request carries only a yes: the server takes the new version from its own check, never from the browser. */
  confirmRepin(entry: Installed | Installed[], packages?: string[]) {
    const list = Array.isArray(entry) ? entry : [entry];
    const names = packages ?? list.map((e) => e.package);

    app
      .confirm({
        title: app.translator.trans('flarum-extension-manager.admin.extensions.repin_confirm_title', { count: names.length }),
        message: app.translator.trans('flarum-extension-manager.admin.extensions.repin_confirm', { count: list.length }),
        details: (
          <ul>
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
      .then((confirmed) => confirmed && this.attrs.onstart(names, 'update', true));
  }

  confirmRemove(e: Installed) {
    app
      .confirm({
        title: app.translator.trans('flarum-extension-manager.admin.extensions.remove_confirm_title', { name: e.name }),
        message: app.translator.trans('flarum-extension-manager.admin.extensions.remove_confirm', { name: e.name }),
        confirmText: app.translator.trans('flarum-extension-manager.admin.extensions.remove'),
        danger: true,
      })
      .then((confirmed) => confirmed && this.attrs.onstart([e.package], 'remove'));
  }

  filterItems(): ItemList<InstalledFilter> {
    const items = new ItemList<InstalledFilter>();

    items.add('libraries', {
      label: app.translator.trans('flarum-extension-manager.admin.sections.discover.tabs.libraries'),
      matches: (entry) => entry.library === true,
      empty: app.translator.trans('flarum-extension-manager.admin.extensions.no_libraries'),
    });

    return items;
  }

  libraryFilter() {
    return (
      <div className="ExtensionManager-chips ExtensionManager-installedFilter">
        {this.filterItems()
          .toArray(true)
          .map((filter) => (
            <Button
              key={filter.itemName}
              className="Button Button--rounded Button--compact"
              aria-pressed={this.attrs.activeFilter === filter.itemName ? 'true' : 'false'}
              onclick={() => this.toggleFilter(filter.itemName)}
            >
              {filter.label}
            </Button>
          ))}
      </div>
    );
  }

  toggleFilter(filter: string): void {
    this.attrs.onfilter(this.attrs.activeFilter === filter ? '' : filter);
  }

  activeFilter(): InstalledFilter | undefined {
    return this.filterItems()
      .toArray(true)
      .find((item) => item.itemName === this.attrs.activeFilter);
  }

  filtered(): Installed[] {
    const filter = this.activeFilter();

    return filter ? this.attrs.installed.filter(filter.matches) : this.attrs.installed;
  }

  sorted(): Installed[] {
    return sortForGrid(this.filtered());
  }

  grid() {
    const packages = this.sorted();

    if (this.attrs.activeFilter && !packages.length) {
      return <Placeholder text={this.activeFilter()?.empty ?? app.translator.trans('flarum-extension-manager.admin.extensions.no_packages')} />;
    }

    return <div className="ExtensionManager-grid">{packages.map((e) => this.card(e))}</div>;
  }

  card(e: Installed) {
    return (
      <div className={classList('ExtensionManager-card', { 'ExtensionManager-card--update': cardOffers(e).highlight })} key={e.id}>
        {keyedItems(this.cardItems(e))}
      </div>
    );
  }

  cardItems(e: Installed): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('top', this.cardLink(e), 30);
    items.add('version', this.cardVersion(e), 20);
    items.add('foot', this.cardFoot(e), 10);

    return items;
  }

  /** The extension's own settings page, the way the Extensions list opens it. A library has none. */
  cardLink(e: Installed) {
    if (e.library) {
      return (
        <div className="ExtensionManager-cardTop" title={app.translator.trans('flarum-extension-manager.admin.extensions.library_why', {}, true)}>
          {this.cardTop(e)}
        </div>
      );
    }

    return (
      <Link
        className="ExtensionManager-cardTop"
        href={app.route('extension', { id: e.id })}
        title={app.translator.trans('flarum-extension-manager.admin.extensions.open_settings', { name: e.name }, true)}
      >
        {this.cardTop(e)}
      </Link>
    );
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

  cardVersion(e: Installed) {
    return (
      <div className="ExtensionManager-meta">
        <bdi>
          {e.update
            ? `${e.update.from} → ${e.update.to}`
            : e.version || app.translator.trans('flarum-extension-manager.admin.extensions.version_unknown')}
        </bdi>
      </div>
    );
  }

  cardFoot(e: Installed) {
    return (
      <div className="ExtensionManager-foot">
        <span className="ExtensionManager-tags">{keyedItems(this.cardTagItems(e))}</span>
        <span className="ExtensionManager-actions">{keyedItems(this.cardActionItems(e))}</span>
      </div>
    );
  }

  cardTagItems(e: Installed): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    if (e.library) {
      items.add(
        'library',
        <span className="ExtensionManager-tag" title={app.translator.trans('flarum-extension-manager.admin.extensions.library_why', {}, true)}>
          {app.translator.trans('flarum-extension-manager.admin.extensions.library')}
        </span>,
        20
      );
    } else {
      items.add(
        'status',
        <span className={classList('ExtensionManager-tag', { 'ExtensionManager-tag--ok': e.enabled })}>
          {e.enabled
            ? app.translator.trans('flarum-extension-manager.admin.extensions.enabled')
            : app.translator.trans('flarum-extension-manager.admin.extensions.disabled')}
        </span>,
        20
      );
    }

    if (e.pathInstall) {
      items.add(
        'pathInstall',
        <span className="ExtensionManager-tag" title={app.translator.trans('flarum-extension-manager.admin.extensions.path_install_why', {}, true)}>
          {app.translator.trans('flarum-extension-manager.admin.extensions.path_install')}
        </span>,
        10
      );
    }

    return items;
  }

  cardActionItems(e: Installed): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();
    const offers = cardOffers(e);

    if (e.update?.notes) {
      items.add(
        'releaseNotes',
        <Button className="Button Button--link" onclick={() => this.showReleaseNotes(e)}>
          {app.translator.trans('flarum-extension-manager.admin.extensions.learn_more')}
        </Button>,
        30
      );
    }

    if (offers.update) {
      items.add(
        'update',
        <Button className="Button Button--primary" disabled={this.attrs.starting} onclick={() => this.update(e)}>
          {app.translator.trans('flarum-extension-manager.admin.extensions.update')}
        </Button>,
        20
      );
    }

    if (offers.remove) {
      items.add(
        'remove',
        <Button className="Button" disabled={this.attrs.starting} onclick={() => this.confirmRemove(e)}>
          {app.translator.trans('flarum-extension-manager.admin.extensions.remove')}
        </Button>,
        10
      );
    }

    return items;
  }

  update(e: Installed) {
    if (cardOffers(e).repin) this.confirmRepin(e);
    else this.attrs.onstart([e.package]);
  }

  showReleaseNotes(e: Installed) {
    app.modal.show(() => import('./ReleaseNotesModal'), { name: e.name, package: e.package, from: e.update!.from, to: e.update!.to });
  }
}
