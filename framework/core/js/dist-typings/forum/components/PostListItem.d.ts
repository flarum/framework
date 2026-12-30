import Component, { type ComponentAttrs } from '../../common/Component';
import type Post from '../../common/models/Post';
import Mithril from 'mithril';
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
    elementAttrs(): {
        role?: string | undefined;
        'aria-setsize'?: string | undefined;
        'aria-posinset'?: number | undefined;
        className: string;
    };
    view(): Mithril.Children;
}
