import Component, { type ComponentAttrs } from 'flarum/common/Component';
import type Mithril from 'mithril';
import type { FoundIcon as IconData } from '../types';
export interface FoundIconAttrs extends ComponentAttrs {
    icon?: IconData | null;
    title: string;
}
export default class FoundIcon extends Component<FoundIconAttrs> {
    /** The image that could not be shown: blocked by a content policy, or by flarum.org. */
    protected failed: string | null;
    view(): JSX.Element;
    drawn(icon: IconData): Mithril.Children;
}
