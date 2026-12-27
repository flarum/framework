import app from '../../admin/app';
import Button from '../../common/components/Button';
import Alert from '../../common/components/Alert';
import LoadingIndicator from '../../common/components/LoadingIndicator';
import AdminPage from './AdminPage';
import type { IPageAttrs } from '../../common/components/Page';
import type { AlertIdentifier } from '../../common/states/AlertManagerState';
import type Mithril from 'mithril';
import indexOnTab from '../utils/indexOnTab';
import type { SettingsTabConfig } from '../utils/AdminRegistry';
import ItemList from '../../common/utils/ItemList';
import SettingsSection from './SettingsSection';
import FormGroup from '../../common/components/FormGroup';
import Stream from '../../common/utils/Stream';

export interface MailSettings {
  data: {
    attributes: {
      fields: Record<string, any>;
      sending: boolean;
      errors: any[];
      canReceiveWebhooks: boolean;
      canProvisionWebhooks: boolean;
      webhookUrl: string | null;
    };
  };
}

export default class MailPage<CustomAttrs extends IPageAttrs = IPageAttrs> extends AdminPage<CustomAttrs> {
  sendingTest = false;
  status?: { sending: boolean; errors: any; canReceiveWebhooks: boolean; canProvisionWebhooks: boolean; webhookUrl: string | null };
  driverFields?: Record<string, any>;
  testEmailSuccessAlert?: AlertIdentifier;
  provisioningWebhook = false;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.refresh();
  }

  headerInfo() {
    return {
      className: 'MailPage',
      icon: 'fas fa-envelope',
      title: app.translator.trans('core.admin.email.title'),
      description: app.translator.trans('core.admin.email.description'),
    };
  }

  refresh() {
    this.loading = true;

    this.status = { sending: false, errors: {}, canReceiveWebhooks: false, canProvisionWebhooks: false, webhookUrl: null };

    app
      .request<MailSettings>({
        method: 'GET',
        url: app.forum.attribute('apiUrl') + '/mail/settings',
      })
      .then((response) => {
        this.driverFields = response.data.attributes.fields;
        this.status!.sending = response.data.attributes.sending;
        this.status!.errors = response.data.attributes.errors;
        this.status!.canReceiveWebhooks = response.data.attributes.canReceiveWebhooks;
        app.forum.pushAttributes({ mailDriverSupportsBounceReporting: this.status!.canReceiveWebhooks });
        this.status!.canProvisionWebhooks = response.data.attributes.canProvisionWebhooks;
        this.status!.webhookUrl = response.data.attributes.webhookUrl;

        this.loading = false;
        m.redraw();
      });
  }

  content(vnode: Mithril.Vnode<CustomAttrs, this>) {
    if (this.loading) {
      return <LoadingIndicator />;
    }

    return this.pageTabs(vnode);
  }

  settingsTabs(): SettingsTabConfig[] {
    return [
      {
        id: 'sending',
        icon: 'fas fa-paper-plane',
        label: app.translator.trans('core.admin.email.sections.sending.label'),
        items: ['ungrouped', 'mail-sending', 'mail-driver'],
      },
      {
        id: 'test',
        icon: 'fas fa-vial',
        label: app.translator.trans('core.admin.email.send_test_mail_heading'),
        items: ['mail-test'],
      },
      {
        id: 'bounces',
        icon: 'fas fa-exclamation-circle',
        label: app.translator.trans('core.admin.email.bounce_handling_heading'),
        items: ['mail-bounces'],
      },
    ];
  }

  pageItems() {
    return this.sectionItems();
  }

  sectionItems(): ItemList<Mithril.Children> {
    const driver = this.setting('mail_driver')();

    const items = this.itemSections(this.mailSettingItems(), [
      {
        id: 'mail-sending',
        description: app.translator.trans('core.admin.email.sections.sending.description'),
        items: ['mail_from', 'mail_format', 'mail_driver'],
      },
      {
        id: 'mail-driver',
        icon: 'fas fa-server',
        label: app.translator.trans(`core.admin.email.${driver}_heading`),
        description: this.driverDescription(driver),
        items: ['mail_driver_settings'],
      },
    ]);

    items.add('mail-test', this.testMailSection(), -10);

    if (this.status!.canReceiveWebhooks) {
      items.add('mail-bounces', this.bounceHandlingForm(), -20);
    }

    return items;
  }

  notSendingAlert(): Mithril.Children {
    return <Alert dismissible={false}>{app.translator.trans('core.admin.email.not_sending_message')}</Alert>;
  }

  testMailSection(): Mithril.Children {
    return (
      <SettingsSection
        id="mail-test"
        description={app.translator.trans('core.admin.email.send_test_mail_text', { email: app.session.user!.email() })}
      >
        {!this.status!.sending && this.notSendingAlert()}
        <div className="Form-group">
          <Button className="Button" disabled={this.sendingTest || this.unsavedTabs().size > 0} onclick={() => this.sendTestEmail()}>
            {app.translator.trans('core.admin.email.send_test_mail_button')}
          </Button>
        </div>
      </SettingsSection>
    );
  }

  /**
   * The description of a driver's settings, if it has one.
   */
  driverDescription(driver: string): Mithril.Children {
    const key = `core.admin.email.${driver}_description`;
    const text = app.translator.trans(key);

    return text === key ? null : text;
  }

  bounceHandlingForm(): Mithril.Children {
    return (
      <SettingsSection id="mail-bounces" description={app.translator.trans('core.admin.email.bounce_handling_text')}>
        {this.buildSettingComponent({
          type: 'bool',
          setting: 'mail_suppress_bounced',
          label: app.translator.trans('core.admin.email.suppress_bounced_label'),
          help: app.translator.trans('core.admin.email.suppress_bounced_help'),
        })}
        {this.buildSettingComponent({
          type: 'text',
          setting: 'mail_webhook_username',
          label: app.translator.trans('core.admin.email.webhook_username_label'),
          help: app.translator.trans('core.admin.email.webhook_username_help'),
        })}
        {this.buildSettingComponent({
          type: 'password',
          setting: 'mail_webhook_password',
          label: app.translator.trans('core.admin.email.webhook_password_label'),
        })}
        {this.status!.webhookUrl && (
          <FormGroup
            type="text"
            label={app.translator.trans('core.admin.email.webhook_url_label')}
            help={app.translator.trans(
              this.status!.canProvisionWebhooks ? 'core.admin.email.webhook_url_provision_help' : 'core.admin.email.webhook_url_help'
            )}
            stream={Stream(this.status!.webhookUrl)}
            readonly
          />
        )}
        {this.status!.canProvisionWebhooks && (
          <div className="ButtonGroup">
            <Button
              className="Button"
              disabled={this.provisioningWebhook || this.unsavedTabs().size > 0}
              onclick={() => this.provisionWebhook(false)}
            >
              {app.translator.trans('core.admin.email.register_webhook_button')}
            </Button>
            <Button className="Button" disabled={this.provisioningWebhook || this.unsavedTabs().size > 0} onclick={() => this.provisionWebhook(true)}>
              {app.translator.trans('core.admin.email.unregister_webhook_button')}
            </Button>
          </div>
        )}
      </SettingsSection>
    );
  }

  mailSettingItems(): ItemList<Mithril.Children> {
    const items = new ItemList<Mithril.Children>();

    const fields = this.driverFields![this.setting('mail_driver')()] || {};
    const fieldKeys = Object.keys(fields);

    if (!this.status!.sending) {
      items.add('status', this.notSendingAlert(), 100);
    }

    items.add(
      'mail_from',
      this.buildSettingComponent({
        type: 'text',
        setting: 'mail_from',
        label: app.translator.trans('core.admin.email.addresses_heading'),
      }),
      80
    );

    items.add(
      'mail_format',
      this.buildSettingComponent({
        type: 'select',
        setting: 'mail_format',
        options: {
          multipart: app.translator.trans('core.admin.email.format.multipart_option'),
          plain: app.translator.trans('core.admin.email.format.plain_option'),
          html: app.translator.trans('core.admin.email.format.html_option'),
        },
        label: app.translator.trans('core.admin.email.format_heading'),
        help: app.translator.trans('core.admin.email.format_help'),
      }),
      70
    );

    items.add(
      'mail_driver',
      this.buildSettingComponent({
        type: 'select',
        setting: 'mail_driver',
        options: Object.keys(this.driverFields!).reduce((memo, val) => ({ ...memo, [val]: val }), {}),
        label: app.translator.trans('core.admin.email.driver_heading'),
      }),
      60
    );

    if (!!fieldKeys.length) {
      items.add(
        'mail_driver_settings',
        <div className="MailPage-MailSettings">
          {fieldKeys.map((field) => {
            const fieldInfo = fields[field];

            // For encryption field, show all help text options above the dropdown
            let helpText;
            if (field === 'mail_encryption') {
              const tlsHelp = app.translator.trans('core.admin.email.mail_encryption_tls_help');
              const sslHelp = app.translator.trans('core.admin.email.mail_encryption_ssl_help');
              const noneHelp = app.translator.trans('core.admin.email.mail_encryption_none_help');

              helpText = (
                <>
                  <div>
                    <strong>TLS:</strong> {tlsHelp}
                  </div>
                  <div>
                    <strong>SSL:</strong> {sslHelp}
                  </div>
                  <div>
                    <strong>None:</strong> {noneHelp}
                  </div>
                </>
              );
            } else {
              const helpKey = `core.admin.email.${field}_help`;
              const translatedHelp = app.translator.trans(helpKey);
              helpText = translatedHelp !== helpKey ? translatedHelp : undefined;
            }

            return (
              <>
                {this.buildSettingComponent({
                  type: typeof fieldInfo === 'string' ? 'text' : typeof fieldInfo === 'boolean' ? 'bool' : 'select',
                  label: app.translator.trans(`core.admin.email.${field}_label`),
                  setting: field,
                  options: fieldInfo,
                  help: helpText,
                })}
                {this.status!.errors[field] && (
                  <div className="ValidationError">
                    {Array.isArray(this.status!.errors[field]) ? (
                      this.status!.errors[field].map((error: string) => <p key={error}>{error}</p>)
                    ) : (
                      <p>{this.status!.errors[field]}</p>
                    )}
                  </div>
                )}
              </>
            );
          })}
        </div>,
        50
      );
    }

    return items;
  }

  sendTestEmail() {
    if (this.sendingTest) return;

    this.sendingTest = true;

    if (this.testEmailSuccessAlert) app.alerts.dismiss(this.testEmailSuccessAlert);

    app
      .request({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/mail/test',
      })
      .then((response) => {
        this.sendingTest = false;
        this.testEmailSuccessAlert = app.alerts.show({ type: 'success' }, app.translator.trans('core.admin.email.send_test_mail_success'));
      })
      .catch((error) => {
        this.sendingTest = false;
        m.redraw();
        throw error;
      });
  }

  provisionWebhook(unregister: boolean) {
    if (this.provisioningWebhook) return;

    this.provisioningWebhook = true;

    app
      .request({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/mail/webhook/provision',
        body: { unregister },
      })
      .then(() => {
        this.provisioningWebhook = false;
        app.alerts.show(
          { type: 'success' },
          app.translator.trans(unregister ? 'core.admin.email.unregister_webhook_success' : 'core.admin.email.register_webhook_success')
        );
        m.redraw();
      })
      .catch((error) => {
        this.provisioningWebhook = false;
        m.redraw();
        throw error;
      });
  }

  onsaved() {
    super.onsaved();

    this.refresh();
  }

  static register() {
    app.generalIndex.group('core-mail', {
      label: app.translator.trans('core.admin.email.title', {}, true),
      icon: {
        name: 'fas fa-envelope',
      },
      link: app.route('mail'),
    });

    app.generalIndex.for('core-mail').add('settings', [
      ...indexOnTab('mail', 'sending', app.translator.trans('core.admin.email.sections.sending.label', {}, true), [
        {
          id: 'mail_from',
          label: app.translator.trans('core.admin.email.addresses_heading', {}, true),
        },
        {
          id: 'mail_format',
          label: app.translator.trans('core.admin.email.format_heading', {}, true),
          help: app.translator.trans('core.admin.email.format_help', {}, true),
        },
        {
          id: 'mail_driver',
          label: app.translator.trans('core.admin.email.driver_heading', {}, true),
        },
      ]),
      ...indexOnTab('mail', 'test', app.translator.trans('core.admin.email.send_test_mail_heading', {}, true), [
        {
          id: 'send_test_mail_heading',
          label: app.translator.trans('core.admin.email.send_test_mail_heading', {}, true),
          help: app.translator.trans('core.admin.email.send_test_mail_text', { email: app.session.user!.email() }, true),
        },
      ]),
    ]);
  }
}
