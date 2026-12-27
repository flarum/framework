import app from '../../forum/app';
import Component, { type ComponentAttrs } from '../../common/Component';
import Button from '../../common/components/Button';
import LoadingIndicator from '../../common/components/LoadingIndicator';
import Placeholder from '../../common/components/Placeholder';
import classList from '../../common/utils/classList';
import type Post from '../../common/models/Post';
import PostListState from '../states/PostListState';
import PostListItem from './PostListItem';

export interface IPostListAttrs extends ComponentAttrs {
  state: PostListState;
}

export default class PostList<CustomAttrs extends IPostListAttrs = IPostListAttrs> extends Component<CustomAttrs> {
  view() {
    const state = this.attrs.state;

    const params = state.getParams();
    const isLoading = state.isInitialLoading() || state.isLoadingNext();

    let loading;

    if (isLoading) {
      loading = <LoadingIndicator />;
    } else if (state.hasNext()) {
      loading = (
        <Button className="Button" onclick={state.loadNext.bind(state)}>
          {app.translator.trans('core.forum.post_list.load_more_button')}
        </Button>
      );
    }

    const pages = this.shownPages(state);
    const hasRows = pages.some((posts) => posts.length);

    // An extension can hide everything loaded so far while there is more to load.
    if (!hasRows && (state.isEmpty() || !loading)) {
      return (
        <div className="PostList">
          <Placeholder text={app.translator.trans('core.forum.post_list.empty_text')} />
        </div>
      );
    }

    return (
      <div
        className={classList('PostList', { 'PostList--searchResults': state.isSearchResults() })}
        role="feed"
        aria-busy={isLoading ? 'true' : 'false'}
      >
        {/* ARIA doesn't allow `feed` on a `ul`, and themes style the `ul` and `li`, so they stay, without a role. */}
        <ul role="none" className="PostList-discussions">
          {/* One list, not one per page; see DiscussionList. */}
          {[
            pages.flat().map((post, index) => (
              <li key={post.id()} data-id={post.id()} role="none">
                <PostListItem post={post} params={params} feedPosition={index + 1} />
              </li>
            )),
          ]}
        </ul>
        <div className="PostList-loadMore" role={loading ? 'article' : undefined}>
          {loading}
        </div>
      </div>
    );
  }

  /**
   * The posts to show from each loaded page, in new arrays that are safe to
   * change. Each can only be listed once, so those an earlier page already
   * lists are left out; see `DiscussionList.shownPages()`.
   */
  shownPages(state: PostListState): Post[][] {
    const listed = new Set<string>();

    return state.getPages().map((page) => page.items.filter((post) => !listed.has(post.id()!) && listed.add(post.id()!)));
  }
}
