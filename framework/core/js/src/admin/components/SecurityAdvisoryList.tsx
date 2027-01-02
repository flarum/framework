import app from '../../admin/app';
import Component, { type ComponentAttrs } from '../../common/Component';
import Link from '../../common/components/Link';
import type Mithril from 'mithril';
import packageTitle from '../utils/packageTitle';
import type { SecurityAdvisory } from '../AdminApplication';

export interface ISecurityAdvisoryListAttrs extends ComponentAttrs {
  advisories: SecurityAdvisory[];
  showPackage?: boolean;
}

export default class SecurityAdvisoryList<
  CustomAttrs extends ISecurityAdvisoryListAttrs = ISecurityAdvisoryListAttrs,
> extends Component<CustomAttrs> {
  view() {
    return (
      <ul className="SecurityAdvisoryList">
        {this.attrs.advisories.map((advisory) => (
          <li key={advisory.id}>{this.advisory(advisory)}</li>
        ))}
      </ul>
    );
  }

  advisory({ package: name, title, link, severity }: SecurityAdvisory): Mithril.Children {
    const label = link ? (
      <Link href={link} external={true} target="_blank">
        {title}
      </Link>
    ) : (
      title
    );

    return app.translator.trans(`core.admin.security_advisories.${this.attrs.showPackage ? 'item_with_package' : 'item'}`, {
      package: packageTitle(name),
      title: label,
      severity: severity ?? 'unknown',
    });
  }
}
