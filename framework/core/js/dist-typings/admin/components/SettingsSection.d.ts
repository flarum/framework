import Component from '../../common/Component';
import type { ComponentAttrs } from '../../common/Component';
import type Mithril from 'mithril';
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
    view(vnode: Mithril.Vnode<CustomAttrs, this>): JSX.Element;
    classNames(): string;
    bodyClassNames(): string;
}
