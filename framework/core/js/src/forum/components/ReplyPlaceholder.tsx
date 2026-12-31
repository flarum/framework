import app from '../../forum/app';
import Component, { type ComponentAttrs } from '../../common/Component';
import username from '../../common/helpers/username';
import DiscussionControls from '../utils/DiscussionControls';
import ComposerPostPreview from './ComposerPostPreview';
import listItems from '../../common/helpers/listItems';
import Avatar from '../../common/components/Avatar';
import type Discussion from '../../common/models/Discussion';
import type Model from '../../common/Model';
import type Mithril from 'mithril';

export interface IReplyPlaceholderAttrs extends ComponentAttrs {
  discussion: Discussion | Model;
  onclick?: () => void;
  composingReply?: () => boolean;
  /** The heading level of the author's name while composing. Defaults to 2; pass 3 below a heading of its own. */
  headingLevel?: 2 | 3;
}

/**
 * The `ReplyPlaceholder` component displays a placeholder for a reply, which,
 * when clicked, opens the reply composer.
 */
export default class ReplyPlaceholder<CustomAttrs extends IReplyPlaceholderAttrs = IReplyPlaceholderAttrs> extends Component<CustomAttrs> {
  protected placeholder?: HTMLElement;

  /** The least height of the preview, in pixels. */
  protected previewMinHeight?: number;

  view() {
    const composingReply = this.attrs.composingReply
      ? this.attrs.composingReply()
      : app.composer.composingReplyTo(this.attrs.discussion as Discussion);

    if (composingReply) {
      const Heading = this.attrs.headingLevel === 3 ? 'h3' : 'h2';

      this.keepPlaceholderHeight();

      return (
        <article className="Post CommentPost editing" aria-busy="true" style={{ minHeight: this.previewMinHeight && `${this.previewMinHeight}px` }}>
          <div className="Post-container">
            <div className="Post-side">
              <Avatar user={app.session.user} className="Post-avatar" />
            </div>
            <div className="Post-main">
              <header className="Post-header">
                <div className="PostUser">
                  <Heading className="PostUser-name">{username(app.session.user)}</Heading>
                  <ul className="PostUser-badges badges badges--packed">{listItems(app.session.user!.badges().toArray())}</ul>
                </div>
              </header>
              <div className="Post-body">
                <ComposerPostPreview className="Post-body" composer={app.composer} surround={this.anchorPreview.bind(this)} />
              </div>
            </div>
          </div>
        </article>
      );
    }

    const reply =
      this.attrs.onclick ||
      (() => {
        DiscussionControls.replyAction.call(this.attrs.discussion, true, false).catch(() => {});
      });

    return (
      <button
        type="button"
        className="Post ReplyPlaceholder"
        onclick={reply}
        oncreate={(vnode: Mithril.VnodeDOM) => (this.placeholder = vnode.dom as HTMLElement)}
      >
        <div className="Post-container">
          <div className="Post-side">
            <Avatar user={app.session.user} className="Post-avatar" />
          </div>
          <div className="Post-main">
            <span className="Post-header">{app.translator.trans('core.forum.post_stream.reply_placeholder')}</span>
          </div>
        </div>
      </button>
    );
  }

  /**
   * Give the preview the room the placeholder takes, while that's still on the
   * page. If the page gets shorter just as the soft keyboard opens, iOS scrolls
   * past its new end and draws the composer partly off the screen.
   */
  protected keepPlaceholderHeight() {
    if (!this.placeholder?.isConnected) return;

    // Beside a docked composer the preview shows, and needs no spare room.
    this.previewMinHeight = app.composer.locksPage() ? $(this.placeholder).outerHeight(true) : undefined;
  }

  anchorPreview(preview: () => void) {
    // Behind a composer that covers it, the page has no preview to follow, and scrolling it with
    // the soft keyboard up makes iOS move the composer off the screen.
    const anchorToBottom = !app.composer.locksPage() && $(window).scrollTop()! + $(window).height()! >= $(document).height()!;

    preview();

    if (anchorToBottom) {
      $(window).scrollTop($(document).height()!);
    }
  }
}
