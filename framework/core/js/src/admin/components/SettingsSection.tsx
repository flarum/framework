import Component from '../../common/Component';
import type { ComponentAttrs } from '../../common/Component';
import type Mithril from 'mithril';
import Icon from '../../common/components/Icon';
import classList from '../../common/utils/classList';

export interface ISettingsSectionAttrs extends ComponentAttrs {
  /** Leave it out when the section is what its tab is named after. */
  label?: Mithril.Children;
  description?: Mithril.Children;
  icon?: string;
  id?: string;
}

/**
 * A group of settings on an admin page, with an optional title and description.
 *
 * The heading and description sit above the fields at every screen size.
 *
 * @example
 * <SettingsSection label="Notifications" description="When we email your members." icon="fas fa-bell">
 *   {this.buildSettingComponent({ setting: 'acme.notify', type: 'bool', label: 'Notify on reply' })}
 * </SettingsSection>
 */
export default class SettingsSection<CustomAttrs extends ISettingsSectionAttrs = ISettingsSectionAttrs> extends Component<CustomAttrs> {
  view(vnode: Mithril.Vnode<CustomAttrs, this>) {
    const { className, label, description, icon, id, ...attrs } = this.attrs;
    const headingId = id && label ? `${id}-heading` : undefined;

    return (
      <section className={classList(this.classNames(), className)} id={id} aria-labelledby={headingId} {...attrs}>
        {label || description ? (
          <header className="SettingsSection-header">
            {label ? (
              <h3 className="SettingsSection-title" id={headingId}>
                {icon ? <Icon name={icon} className="SettingsSection-icon" /> : null}
                {label}
              </h3>
            ) : null}
            {description ? <p className="SettingsSection-description helpText">{description}</p> : null}
          </header>
        ) : null}
        <div className={this.bodyClassNames()}>{vnode.children}</div>
      </section>
    );
  }

  classNames(): string {
    return 'SettingsSection';
  }

  bodyClassNames(): string {
    return 'SettingsSection-body';
  }
}
