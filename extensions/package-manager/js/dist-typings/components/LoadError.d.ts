import Component, { type ComponentAttrs } from 'flarum/common/Component';
import type Mithril from 'mithril';
export interface LoadErrorAttrs extends ComponentAttrs {
    message: Mithril.Children;
    /** The exception's own text. */
    detail?: string | null;
    onretry: () => void;
}
export default class LoadError extends Component<LoadErrorAttrs> {
    view(): JSX.Element;
}
