import Component from 'flarum/common/Component';
import Button from 'flarum/common/components/Button';
import type { IButtonAttrs } from 'flarum/common/components/Button';
import type Mithril from 'mithril';

/**
 * The button above the discussion list that adds the new activity to it.
 *
 * Its `onclick` attr releases the activity.
 */
export default class NewActivityButton<CustomAttrs extends IButtonAttrs = IButtonAttrs> extends Component<CustomAttrs> {
  view(vnode: Mithril.Vnode<CustomAttrs, this>): Mithril.Children {
    return (
      <Button {...this.attrs} onclick={this.onclick.bind(this)}>
        {vnode.children}
      </Button>
    );
  }

  onclick(event: MouseEvent): void {
    // The button is gone once the list has been rendered.
    const container = this.element.parentElement!;

    this.attrs.onclick?.(event);
    m.redraw.sync();

    this.showList(container);
  }

  /**
   * The button stays in view down the page, where the reader wouldn't see what
   * was added, so bring the top of the list into view unless it already is. The
   * list's `scroll-margin-top` keeps it clear of the header.
   */
  showList(container: Element): void {
    const list = container.querySelector('.DiscussionList');

    if (!list) return;

    const margin = parseFloat(getComputedStyle(list).getPropertyValue('scroll-margin-top')) || 0;

    if (list.getBoundingClientRect().top < margin) list.scrollIntoView();
  }
}
