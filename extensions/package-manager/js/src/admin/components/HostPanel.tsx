import app from 'flarum/admin/app';
import SettingsSection from 'flarum/admin/components/SettingsSection';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import Icon from 'flarum/common/components/Icon';
import ItemList from 'flarum/common/utils/ItemList';
import type Mithril from 'mithril';
import { alertError } from '../errors';
import keyedItems from '../keyedItems';
import type { HostCheck, HostReport, TranslationParams } from '../types';

export interface HostPanelAttrs extends ComponentAttrs {
  host: HostReport | null;
  onchange?: () => void;
}

const MARKS = { ok: 'fas fa-circle-check', warn: 'fas fa-triangle-exclamation', fail: 'fas fa-circle-xmark' };

/** A line of the report the server sent as a key relative to this extension's admin strings. */
function hostLine(key: string, params?: TranslationParams): Mithril.Children {
  return app.translator.trans('flarum-extension-manager.admin.' + key, params || {});
}

/**
 * What this host will and will not let the Extension Manager do, shown before
 * anything is pressed. Each row says what it means, not just what it is.
 *
 * Rows that arrive as keys are translated here; the others arrive as text.
 */
export default class HostPanel extends Component<HostPanelAttrs> {
  phpPath: string | null = null;
  /** Which button is waiting for the server. */
  saving: 'save' | 'clear' | null = null;

  view() {
    const host = this.attrs.host;

    if (!host) return null;

    if (this.phpPath === null) this.phpPath = host.checks.find((c) => c.id === 'php')?.override || '';

    return keyedItems(this.sectionItems(host));
  }

  sectionItems(host: HostReport): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add('checks', this.checks(host), 20);

    if (host.checks.some((c) => c.id === 'php')) items.add('php', this.phpSetting(), 10);

    return items;
  }

  checks(host: HostReport) {
    return (
      <SettingsSection className="ExtensionManager-host" description={host.summaryKey ? hostLine(host.summaryKey) : host.summary}>
        <ul className="ExtensionManager-checks">{keyedItems(this.checkItems(host))}</ul>
      </SettingsSection>
    );
  }

  /** One row for each check the server made, named by the check's id, in the server's order with room between them for others. */
  checkItems(host: HostReport): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    host.checks.forEach((c, i) => items.add(c.id, this.check(c), (host.checks.length - i) * 10));

    return items;
  }

  check(c: HostCheck) {
    return (
      <li className="ExtensionManager-check">
        {this.mark(c.warn ? 'warn' : c.ok ? 'ok' : 'fail')}
        <div>
          <strong>{c.whatKey ? hostLine(c.whatKey, c.whatParams) : c.what}</strong>
          {c.whyKeys ? c.whyKeys.map((line) => <p className="helpText">{hostLine(line.key, line.params)}</p>) : <p className="helpText">{c.why}</p>}
        </div>
      </li>
    );
  }

  /** A row's status: an icon for the eye, its name for a screen reader. */
  mark(status: keyof typeof MARKS) {
    const label = app.translator.trans('flarum-extension-manager.admin.host.status.' + status, {}, true);

    return (
      <span className={'ExtensionManager-check-mark ExtensionManager-check-mark--' + status} title={label}>
        <Icon name={MARKS[status]} />
        <span className="visually-hidden">{label}</span>
      </span>
    );
  }

  /** Where the admin can point the Extension Manager at the command-line PHP itself. */
  phpSetting() {
    return (
      <SettingsSection
        id="extension-manager-php"
        label={app.translator.trans('flarum-extension-manager.admin.host.php_setting_label')}
        description={app.translator.trans('flarum-extension-manager.admin.host.php_setting_help')}
      >
        <form
          className="ExtensionManager-fieldRow"
          onsubmit={(e: Event) => {
            e.preventDefault();
            this.savePath();
          }}
        >
          {keyedItems(this.phpControlItems())}
        </form>
      </SettingsSection>
    );
  }

  phpControlItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    items.add(
      'path',
      <input
        className="FormControl"
        aria-labelledby="extension-manager-php-heading"
        placeholder="/opt/plesk/php/8.5/bin/php"
        spellcheck={false}
        value={this.phpPath}
        oninput={(e: InputEvent) => (this.phpPath = (e.target as HTMLInputElement).value)}
      />,
      30
    );
    items.add(
      'save',
      <Button className="Button Button--primary" type="submit" loading={this.saving === 'save'} disabled={this.saving === 'clear'}>
        {app.translator.trans('flarum-extension-manager.admin.host.php_setting_save')}
      </Button>,
      20
    );
    items.add(
      'clear',
      <Button className="Button" loading={this.saving === 'clear'} disabled={this.saving === 'save'} onclick={() => this.clearPath()}>
        {app.translator.trans('flarum-extension-manager.admin.host.php_setting_clear')}
      </Button>,
      10
    );

    return items;
  }

  savePath() {
    this.save('save', (this.phpPath || '').trim());
  }

  clearPath() {
    this.phpPath = '';
    this.save('clear', '');
  }

  save(button: 'save' | 'clear', path: string) {
    if (this.saving) return;

    this.saving = button;

    app
      .request({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/extension-manager/config',
        body: { action: 'set-php', path },
        // The refusal names what is wrong with the path, in the server's words.
        errorHandler: alertError('flarum-extension-manager.admin.composer.config_failed'),
      })
      .then(() => {
        app.alerts.show(
          { type: 'success' },
          path
            ? app.translator.trans('flarum-extension-manager.admin.host.php_setting_saved')
            : app.translator.trans('flarum-extension-manager.admin.host.php_setting_cleared')
        );
        this.attrs.onchange?.();
      })
      .catch(() => {
        // Already shown by alertError.
      })
      .then(() => {
        this.saving = null;
        m.redraw();
      });
  }
}
