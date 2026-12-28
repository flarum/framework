import Component from 'flarum/common/Component';
import type { IButtonAttrs } from 'flarum/common/components/Button';
import type Mithril from 'mithril';
/**
 * The button above the discussion list that adds the new activity to it.
 *
 * Its `onclick` attr releases the activity.
 */
export default class NewActivityButton<CustomAttrs extends IButtonAttrs = IButtonAttrs> extends Component<CustomAttrs> {
    view(vnode: Mithril.Vnode<CustomAttrs, this>): Mithril.Children;
    onclick(event: MouseEvent): void;
    /**
     * The button stays in view down the page, where the reader wouldn't see what
     * was added, so bring the top of the list into view unless it already is. The
     * list's `scroll-margin-top` keeps it clear of the header.
     */
    showList(container: Element): void;
}
