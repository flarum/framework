import Component from 'flarum/common/Component';
import type { ComponentAttrs } from 'flarum/common/Component';
import UserCard from 'flarum/forum/components/UserCard';
import type User from 'flarum/common/models/User';
import type Mithril from 'mithril';

import fixedHeaderBottom from '../utils/fixedHeaderBottom';

const VIEWPORT_MARGIN = 10;

export interface IUserMentionCardAttrs extends ComponentAttrs {
  user: User;
  mention: HTMLElement;
  onclose: () => void;
}

export default class UserMentionCard<CustomAttrs extends IUserMentionCardAttrs = IUserMentionCardAttrs> extends Component<CustomAttrs> {
  view() {
    return (
      <div className="UserMentionCard">
        <UserCard user={this.attrs.user} className="UserCard--popover" controlsButtonClassName="Button Button--icon Button--flat" />
      </div>
    );
  }

  oncreate(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.oncreate(vnode);

    this.position();
    document.addEventListener('keydown', this.onkeydown, true);
  }

  onupdate(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.onupdate(vnode);

    this.position();
  }

  onremove(vnode: Mithril.VnodeDOM<CustomAttrs, this>) {
    super.onremove(vnode);

    document.removeEventListener('keydown', this.onkeydown, true);
  }

  // Caught on its way down, so the same key press doesn't close the composer too.
  onkeydown = (e: KeyboardEvent) => {
    if (e.key !== 'Escape') return;

    e.stopPropagation();
    this.attrs.onclose();
  };

  position() {
    const { mention } = this.attrs;
    const body = mention.closest('.Post-body')!.getBoundingClientRect();
    const { top, bottom, left, right } = mention.getBoundingClientRect();
    const { width, height } = this.element.getBoundingClientRect();

    const fitsAbove = top - height >= fixedHeaderBottom();

    // Within the post where it fits, and always within the window.
    const inPost =
      getComputedStyle(mention).direction === 'rtl'
        ? Math.min(body.right - width, Math.max(body.left, right - width))
        : Math.max(body.left, Math.min(body.right - width, left));
    const maxLeft = document.documentElement.clientWidth - VIEWPORT_MARGIN - width;

    this.$().offset({
      top: window.scrollY + (fitsAbove ? top - height : bottom),
      left: window.scrollX + Math.max(VIEWPORT_MARGIN, Math.min(maxLeft, inPost)),
    });
  }
}
