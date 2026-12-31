import Component, { type ComponentAttrs } from 'flarum/common/Component';
import Icon from 'flarum/common/components/Icon';
import type Mithril from 'mithril';
import type { FoundIcon as IconData } from '../types';

export interface FoundIconAttrs extends ComponentAttrs {
  icon?: IconData | null;
  title: string;
}

export default class FoundIcon extends Component<FoundIconAttrs> {
  /** The image that could not be shown: blocked by a content policy, or by flarum.org. */
  protected failed: string | null = null;

  view() {
    const { icon, title } = this.attrs;
    const drawn = icon && this.drawn(icon);

    return (
      <span
        className="ExtensionIcon ExtensionManager-icon"
        // An initial keeps the forum's own colours: the extension's were chosen for its icon.
        style={drawn ? { color: icon.color ?? undefined, backgroundColor: icon.backgroundColor ?? undefined } : undefined}
      >
        {drawn || title.charAt(0).toUpperCase()}
      </span>
    );
  }

  drawn(icon: IconData): Mithril.Children {
    const { image, name } = icon;

    if (image && image !== this.failed) {
      return <img src={image} alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer" onerror={() => (this.failed = image)} />;
    }

    return name ? <Icon name={name} /> : null;
  }
}
