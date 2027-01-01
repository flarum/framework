import app from '../../admin/app';
import Component, { type ComponentAttrs } from '../../common/Component';
import Button from '../../common/components/Button';
import Link from '../../common/components/Link';
import humanTime from '../../common/helpers/humanTime';
import punctuateSeries from '../../common/helpers/punctuateSeries';
import type Mithril from 'mithril';
import type { SecurityAdvisoriesStatus } from '../AdminApplication';
import packageTitle from '../utils/packageTitle';

export default class SecurityAdvisoriesCheck<CustomAttrs extends ComponentAttrs = ComponentAttrs> extends Component<CustomAttrs> {
  loading = false;
  message: Mithril.Children = null;

  view() {
    return (
      <div className="Form-group SecurityAdvisoriesCheck">
        <label>{app.translator.trans('core.admin.basics.security_advisories_heading')}</label>
        <div className="helpText">
          {app.translator.trans('core.admin.basics.security_advisories_text', {
            a: <Link href="https://packagist.org/apidoc#list-security-advisories" target="_blank" external={true} />,
          })}
        </div>
        <div className="Form-row">
          <Button className="Button" onclick={() => this.check()} loading={this.loading}>
            {app.translator.trans('core.admin.basics.security_advisories_sync_button')}
          </Button>
          <span className="helpText SecurityAdvisoriesCheck-message" aria-live="polite">
            {this.message}
          </span>
        </div>
        <div className="helpText">{this.coverage()}</div>
      </div>
    );
  }

  coverage(): Mithril.Children {
    const { checkedAt, unchecked } = app.data.securityAdvisories;

    if (!checkedAt) return app.translator.trans('core.admin.basics.security_advisories_never_checked');

    return [
      app.translator.trans('core.admin.basics.security_advisories_last_checked', { time: humanTime(new Date(checkedAt)) }),
      !!unchecked.length && [
        ' ',
        app.translator.trans('core.admin.basics.security_advisories_unchecked', { packages: punctuateSeries(unchecked.map(packageTitle)) }),
      ],
    ];
  }

  async check(): Promise<void> {
    this.loading = true;
    this.message = null;

    try {
      app.data.securityAdvisories = await app.request<SecurityAdvisoriesStatus>({
        method: 'POST',
        url: app.forum.attribute('apiUrl') + '/extensions/advisories/sync',
        errorHandler: () => {},
      });

      this.message = app.translator.trans('core.admin.basics.security_advisories_sync_success', {
        count: app.data.securityAdvisories.advisories.length,
        a: <Link href={app.route('dashboard')} />,
      });
    } catch {
      this.message = app.translator.trans('core.admin.basics.security_advisories_sync_error');
    } finally {
      this.loading = false;
      m.redraw();
    }
  }
}
