import app from '../../admin/app';
import Component, { type ComponentAttrs } from '../../common/Component';
import Link from '../../common/components/Link';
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

  advisory({ package: name, title, link, severity }: SecurityAdvisory) {
    return (
      <>
        {this.attrs.showPackage && <strong>{this.packageTitle(name)}: </strong>}
        {link ? (
          <Link href={link} external={true} target="_blank">
            {title}
          </Link>
        ) : (
          title
        )}
        {severity && ['critical', 'high', 'medium', 'low'].includes(severity) && (
          <> ({app.translator.trans(`core.admin.security_advisories.severity.${severity}`)})</>
        )}
      </>
    );
  }

  packageTitle(name: string): string {
    if (name === 'flarum/core') return 'Flarum';

    return Object.values(app.data.extensions).find((extension) => extension.name === name)?.extra['flarum-extension'].title ?? name;
  }
}
