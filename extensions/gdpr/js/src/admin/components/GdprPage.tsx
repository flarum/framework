import app from 'flarum/admin/app';
import AdminPage, { AdminHeaderAttrs } from 'flarum/admin/components/AdminPage';
import LoadingIndicator from 'flarum/common/components/LoadingIndicator';
import type { IPageAttrs } from 'flarum/common/components/Page';
import type Mithril from 'mithril';
import DataType from '../models/DataType';
import Tooltip from 'flarum/common/components/Tooltip';
import ExtensionLink from './ExtensionLink';
import LinkButton from 'flarum/common/components/LinkButton';
import Form from 'flarum/common/components/Form';
import Icon from 'flarum/common/components/Icon';

type ColumnMeta = { type: string; length: number | null; default: string | null; nullable: boolean };
type UserColumnsData = {
  allColumns: Record<string, ColumnMeta>;
  removableColumns: Record<string, string | null>;
  piiKeys: string[];
  piiKeyExtensions: Record<string, string | null>;
};

export default class GdprPage<CustomAttrs extends IPageAttrs = IPageAttrs> extends AdminPage<CustomAttrs> {
  gdprDataTypes: DataType[] = [];
  userColumnsData: UserColumnsData | null = null;

  oninit(vnode: Mithril.Vnode<CustomAttrs, this>) {
    super.oninit(vnode);

    this.loadGdprDataTypes();
    this.loadUserColumnsData();
  }

  headerInfo(): AdminHeaderAttrs {
    return {
      className: 'GdprPage--header',
      icon: 'fas fa-user-shield',
      title: app.translator.trans('flarum-gdpr.admin.gdpr_page.heading'),
      description: app.translator.trans('flarum-gdpr.admin.gdpr_page.description'),
    };
  }

  loadGdprDataTypes() {
    this.loading = true;
    app.store.find<DataType[]>('gdpr-datatypes').then((dataTypes) => {
      this.gdprDataTypes = dataTypes;
      this.loading = false;
      m.redraw();
    });
  }

  loadUserColumnsData() {
    app
      .request<{ data: UserColumnsData }>({
        method: 'GET',
        url: app.forum.attribute('apiUrl') + '/gdpr-datatypes/user-columns',
      })
      .then((response) => {
        this.userColumnsData = response.data;
        m.redraw();
      });
  }

  content(): Mithril.Children {
    if (this.loading) {
      return <LoadingIndicator />;
    }

    return (
      <div className="GdprPage">
        <Form>
          <div className="Form-group">
            <label>{app.translator.trans('flarum-gdpr.admin.gdpr_page.settings.heading')}</label>
            <p className="helpText">{app.translator.trans('flarum-gdpr.admin.gdpr_page.settings.help_text')}</p>
            <LinkButton className="Button" href={app.route('extension', { id: 'flarum-gdpr' })}>
              {app.translator.trans('flarum-gdpr.admin.gdpr_page.settings.extension_settings_button')}
            </LinkButton>
          </div>

          <div className="Form-group">
            <label id="GdprPage-dataTypes">{app.translator.trans('flarum-gdpr.admin.gdpr_page.data_types.title')}</label>
            <p className="helpText">{app.translator.trans('flarum-gdpr.admin.gdpr_page.data_types.help_text')}</p>
            {this.grid()}
          </div>

          <div className="Form-group">
            <label id="GdprPage-userColumns">{app.translator.trans('flarum-gdpr.admin.gdpr_page.user_table_data.title')}</label>
            <p className="helpText">{app.translator.trans('flarum-gdpr.admin.gdpr_page.user_table_data.help_text')}</p>
            {this.userColumnsData ? this.userColumnTable(this.userColumnsData) : <LoadingIndicator />}
          </div>
        </Form>
      </div>
    );
  }

  grid() {
    return (
      <div className="GdprTable-wrapper" role="region" tabindex="0" aria-labelledby="GdprPage-dataTypes">
        <table className="GdprTable" aria-labelledby="GdprPage-dataTypes">
          <thead>
            <tr>
              <th scope="col">{app.translator.trans('flarum-gdpr.admin.gdpr_page.data_types.type')}</th>
              <th scope="col">{app.translator.trans('flarum-gdpr.admin.gdpr_page.data_types.export_description')}</th>
              <th scope="col">{app.translator.trans('flarum-gdpr.admin.gdpr_page.data_types.anonymize_description')}</th>
              <th scope="col">{app.translator.trans('flarum-gdpr.admin.gdpr_page.data_types.delete_description')}</th>
              <th scope="col">{app.translator.trans('flarum-gdpr.admin.gdpr_page.data_types.extension')}</th>
            </tr>
          </thead>
          <tbody>
            {this.gdprDataTypes.map((dataType) => (
              <tr key={dataType.id()}>
                <th scope="row">
                  <Tooltip text={dataType.id()}>
                    <span className="helpText">{dataType.type()}</span>
                  </Tooltip>
                </th>
                <td className="helpText">{dataType.exportDescription()}</td>
                <td className="helpText">{dataType.anonymizeDescription()}</td>
                <td className="helpText">{dataType.deleteDescription()}</td>
                <td>
                  <ExtensionLink extension={dataType.extension() ? app.data.extensions[dataType.extension() as string] : null} />
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    );
  }

  userColumnTable({ allColumns, removableColumns, piiKeys, piiKeyExtensions }: UserColumnsData): Mithril.Children {
    const t = (key: string) => app.translator.trans(`flarum-gdpr.admin.gdpr_page.user_table_data.${key}`);

    return (
      <div className="GdprTable-wrapper" role="region" tabindex="0" aria-labelledby="GdprPage-userColumns">
        <table className="GdprTable GdprTable--userColumns" aria-labelledby="GdprPage-userColumns">
          <thead>
            <tr>
              <th scope="col">{t('column')}</th>
              <th scope="col">{t('type')}</th>
              <th scope="col">{t('nullable')}</th>
              <th scope="col">{t('pii')}</th>
              <th scope="col">{t('redacted_on_export')}</th>
              <th scope="col">{t('extension')}</th>
            </tr>
          </thead>
          <tbody>
            {Object.entries(allColumns).map(([column, meta]) => {
              const isPii = piiKeys.includes(column);
              const redactedByExtension = column in removableColumns ? removableColumns[column] : undefined;
              const isRedacted = redactedByExtension !== undefined;
              const extensionId = redactedByExtension ?? (column in piiKeyExtensions ? piiKeyExtensions[column] : null);

              return (
                <tr key={column}>
                  <th scope="row">
                    <code>{column}</code>
                  </th>
                  <td className="helpText">{meta.type}</td>
                  <td className="helpText">{meta.nullable ? t('yes') : t('no')}</td>
                  <td>
                    {isPii ? (
                      <Tooltip text={t('pii_tooltip')}>
                        <span className="GdprPiiBadge">
                          <Icon name="fas fa-user-secret" /> {t('yes')}
                        </span>
                      </Tooltip>
                    ) : (
                      <span className="helpText">{t('no')}</span>
                    )}
                  </td>
                  <td>
                    {isRedacted ? (
                      <Tooltip text={t('redacted_on_export_tooltip')}>
                        <span>{t('yes')}</span>
                      </Tooltip>
                    ) : (
                      <span className="helpText">{t('no')}</span>
                    )}
                  </td>
                  <td>
                    <ExtensionLink extension={extensionId ? (app.data.extensions[extensionId] ?? null) : null} />
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    );
  }
}
