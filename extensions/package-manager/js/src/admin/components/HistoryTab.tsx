import app from 'flarum/admin/app';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import Placeholder from 'flarum/common/components/Placeholder';
import fullTime from 'flarum/common/helpers/fullTime';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import keyedItems from '../keyedItems';
import type { HistoryEntry, Installed, RunState } from '../types';

export interface HistoryTabAttrs extends ComponentAttrs {
  history: HistoryEntry[];
  installed: Installed[];
  /** The id of the entry that can still be undone, if any: see ExtensionManagerPage.undoableFromHistory. */
  undoable?: string | null;
  /** The entry that can no longer be undone, and why: see ExtensionManagerPage.undoRefusedInHistory. */
  undoRefused?: { id: string; reason: string } | null;
  rollingBack?: boolean;
  onundo?: () => void;
}

/** What changed on this forum, and when. */
export default class HistoryTab extends Component<HistoryTabAttrs> {
  view() {
    const history = this.attrs.history || [];

    if (!history.length) return <Placeholder text={app.translator.trans('flarum-extension-manager.admin.sections.queue.none')} />;

    const names = this.names();

    return <ol className="ExtensionManager-history">{history.map((entry) => this.entry(entry, names))}</ol>;
  }

  /** Each package's name for people. One no longer installed has none, and goes by its package name. */
  names(): Record<string, string> {
    const names: Record<string, string> = { 'flarum/core': app.translator.trans('flarum-extension-manager.admin.sections.queue.flarum', {}, true) };

    (this.attrs.installed || []).forEach((e) => (names[e.package] = e.name));

    return names;
  }

  entry(entry: HistoryEntry, names: Record<string, string>) {
    return (
      <li key={entry.id} className={'ExtensionManager-historyItem is-' + entry.state}>
        {keyedItems(this.entryItems(entry, names))}
      </li>
    );
  }

  entryItems(entry: HistoryEntry, names: Record<string, string>): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'head',
      <div className="ExtensionManager-historyHead">
        <span className={'ExtensionManager-tag' + this.tone(entry.state)}>{this.outcome(entry)}</span>
        {fullTime(new Date(entry.at * 1000))}
      </div>,
      40
    );
    items.add('changes', this.changes(entry, names), 30);

    if (entry.migrations) {
      items.add(
        'migrations',
        <div className="ExtensionManager-historyNote">
          {app.translator.trans('flarum-extension-manager.admin.sections.queue.migrations', { count: entry.migrations })}
        </div>,
        20
      );
    }

    if (entry.id === this.attrs.undoable && this.attrs.onundo) {
      items.add(
        'undo',
        <Button className="Button ExtensionManager-historyUndo" loading={this.attrs.rollingBack} onclick={() => this.attrs.onundo?.()}>
          {app.translator.trans('flarum-extension-manager.admin.run.roll_back')}
        </Button>,
        10
      );
    }

    if (entry.id === this.attrs.undoRefused?.id) {
      items.add('undoRefused', <div className="ExtensionManager-historyNote">{this.attrs.undoRefused.reason}</div>, 10);
    }

    return items;
  }

  /** The packages somebody asked for lead; what came along with them follows. */
  changes(entry: HistoryEntry, names: Record<string, string>) {
    const requested = entry.requested || [];
    const changes = [...(entry.changes || [])].sort((a, b) => Number(requested.includes(b.package)) - Number(requested.includes(a.package)));

    return (
      <ul className="ExtensionManager-historyChanges">
        {changes.length ? (
          changes.map((c) => (
            <li key={c.package}>
              <b>{names[c.package] || c.package}</b> {names[c.package] ? <span className="ExtensionManager-pkg">{c.package} </span> : null}
              <span className="ExtensionManager-historyVersions">
                {c.op === 'add' ? (
                  app.translator.trans('flarum-extension-manager.admin.sections.queue.new_version', { version: c.to })
                ) : c.op === 'remove' ? (
                  app.translator.trans('flarum-extension-manager.admin.sections.queue.removed_version', { version: c.from })
                ) : (
                  <bdi>{`${c.from} → ${c.to}`}</bdi>
                )}
              </span>
            </li>
          ))
        ) : (
          <li>{requested.join(', ') || app.translator.trans('flarum-extension-manager.admin.sections.queue.nothing')}</li>
        )}
      </ul>
    );
  }

  protected outcome(entry: HistoryEntry) {
    if (entry.state === 'rolled-back') return app.translator.trans('flarum-extension-manager.admin.sections.queue.statuses.rolled_back');
    if (entry.state === 'failed') return app.translator.trans('flarum-extension-manager.admin.sections.queue.statuses.failure');

    return entry.mode === 'install'
      ? app.translator.trans('flarum-extension-manager.admin.sections.queue.operations.extension_install')
      : entry.mode === 'remove'
        ? app.translator.trans('flarum-extension-manager.admin.sections.queue.operations.extension_remove')
        : app.translator.trans('flarum-extension-manager.admin.sections.queue.operations.extension_update');
  }

  protected tone(state: RunState): string {
    return state === 'done' ? ' ExtensionManager-tag--ok' : state === 'failed' ? ' ExtensionManager-tag--warn' : '';
  }
}
