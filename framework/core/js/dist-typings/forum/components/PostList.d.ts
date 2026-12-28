import Component, { type ComponentAttrs } from '../../common/Component';
import type Post from '../../common/models/Post';
import PostListState from '../states/PostListState';
export interface IPostListAttrs extends ComponentAttrs {
    state: PostListState;
}
export default class PostList<CustomAttrs extends IPostListAttrs = IPostListAttrs> extends Component<CustomAttrs> {
    view(): JSX.Element;
    /**
     * The posts to show from each loaded page, in new arrays that are safe to
     * change. Each can only be listed once, so those an earlier page already
     * lists are left out; see `DiscussionList.shownPages()`.
     */
    shownPages(state: PostListState): Post[][];
}
