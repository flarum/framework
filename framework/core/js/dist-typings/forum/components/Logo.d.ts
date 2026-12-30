import Component, { type ComponentAttrs } from '../../common/Component';
import type Mithril from 'mithril';
export interface ILogoAttrs extends ComponentAttrs {
    /**
     * Whether this is the logo in the phone header, rather than the one in the
     * header, which phones show in the menu.
     */
    phone?: boolean;
}
/**
 * The forum's logo, or its title when it has none: what is inside the links to
 * the home page in the header and the phone header.
 *
 * The server renders the same, in `views/frontend/logo.blade.php`, and that
 * stays in place unless an initializer changes this component.
 */
export default class Logo<CustomAttrs extends ILogoAttrs = ILogoAttrs> extends Component<CustomAttrs> {
    /**
     * Extensions change it with `extend()` and `override()`, which replace what is
     * on its prototype.
     */
    static isChanged(): boolean;
    view(): Mithril.Children;
    image(url: string, className?: string): Mithril.Children;
    title(): Mithril.Children;
}
