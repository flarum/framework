import Component, { type ComponentAttrs } from '../../common/Component';
import type Post from '../../common/models/Post';
import Mithril from 'mithril';
import app from '../app';
import Link from '../../common/components/Link';
import CommentPost from './CommentPost';
import { PostListParams } from '../states/PostListState';

export interface IPostListItemAttrs extends ComponentAttrs {
  post: Post;
  params: PostListParams;
  /**
   * Where the item is in the feed that lists it, counting from 1. Leave it out
   * where the item isn't part of a feed.
   */
  feedPosition?: number;
}

export default class PostListItem<CustomAttrs extends IPostListItemAttrs = IPostListItemAttrs> extends Component<CustomAttrs> {
  elementAttrs() {
    return {
      className: 'PostListItem',
      ...(this.attrs.feedPosition && { role: 'article', 'aria-setsize': '-1', 'aria-posinset': this.attrs.feedPosition }),
    };
  }

  view(): Mithril.Children {
    const post = this.attrs.post;

    return (
      <div {...this.elementAttrs()}>
        <div className="PostListItem-discussion">
          {app.translator.trans('core.forum.post_list.in_discussion_text', {
            discussion: <Link href={app.route.post(post)}>{post.discussion().title()}</Link>,
          })}
        </div>

        <CommentPost post={post} params={this.attrs.params} />
      </div>
    );
  }
}
