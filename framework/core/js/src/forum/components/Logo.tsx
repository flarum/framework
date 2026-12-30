import app from '../app';
import Component, { type ComponentAttrs } from '../../common/Component';
import classList from '../../common/utils/classList';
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
  static isChanged(): boolean {
    return Object.entries(Object.getOwnPropertyDescriptors(this.prototype)).some(
      ([name, { value, get }]) => get || value !== coreMethods[name]?.value
    );
  }

  view(): Mithril.Children {
    const logo = app.forum.attribute<string | null>('logoUrl');
    const darkModeLogo = app.forum.attribute<string | null>('logoDarkModeUrl');

    if (!logo) return this.title();

    return [this.image(logo), darkModeLogo && this.image(darkModeLogo, 'Header-logo--dark-mode')];
  }

  image(url: string, className?: string): Mithril.Children {
    // Decoding it in step with the page keeps it from blinking as it replaces
    // the server's.
    return (
      <img
        src={url}
        alt={app.forum.attribute<string>('title')}
        className={classList('Header-logo', className)}
        fetchpriority="high"
        decoding="sync"
      />
    );
  }

  title(): Mithril.Children {
    // Bare text would leave extensions' hooks without an element to work with.
    return <span>{app.forum.attribute<string>('title')}</span>;
  }
}

const coreMethods: Record<string, PropertyDescriptor> = Object.getOwnPropertyDescriptors(Logo.prototype);
