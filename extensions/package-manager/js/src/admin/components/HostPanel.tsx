import app from 'flarum/admin/app';
import SettingsSection from 'flarum/admin/components/SettingsSection';
import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import Icon from 'flarum/common/components/Icon';
import type Mithril from 'mithril';
import { alertError } from '../errors';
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

    const phpRow = host.checks.find((c) => c.id === 'php');

    if (this.phpPath === null) this.phpPath = phpRow?.override || '';

    return (
      <>
        <SettingsSection className="ExtensionManager-host" description={host.summaryKey ? hostLine(host.summaryKey) : host.summary}>
          <ul className="ExtensionManager-checks">{host.checks.map((c) => this.check(c))}</ul>
        </SettingsSection>
        {phpRow ? this.phpSetting() : null}
      </>
    );
  }

  check(c: HostCheck) {
    return (
      <li className="ExtensionManager-check" key={c.id}>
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
            this.save('save', (this.phpPath || '').trim());
          }}
        >
          <input
            className="FormControl"
            aria-labelledby="extension-manager-php-heading"
            placeholder="/opt/plesk/php/8.5/bin/php"
            spellcheck={false}
            value={this.phpPath}
            oninput={(e: InputEvent) => (this.phpPath = (e.target as HTMLInputElement).value)}
          />
          <Button className="Button Button--primary" type="submit" loading={this.saving === 'save'} disabled={this.saving === 'clear'}>
            {app.translator.trans('flarum-extension-manager.admin.host.php_setting_save')}
          </Button>
          <Button
            className="Button"
            loading={this.saving === 'clear'}
            disabled={this.saving === 'save'}
            onclick={() => {
              this.phpPath = '';
              this.save('clear', '');
            }}
          >
            {app.translator.trans('flarum-extension-manager.admin.host.php_setting_clear')}
          </Button>
        </form>
      </SettingsSection>
    );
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
