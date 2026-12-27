import app from '../../forum/app';
import Component from '../../common/Component';
import DiscussionListItem from './DiscussionListItem';
import Button from '../../common/components/Button';
import LoadingIndicator from '../../common/components/LoadingIndicator';
import Placeholder from '../../common/components/Placeholder';
import classList from '../../common/utils/classList';

/**
 * The `DiscussionList` component displays a list of discussions.
 *
 * ### Attrs
 *
 * - `state` A DiscussionListState object that represents the discussion lists's state.
 */
export default class DiscussionList extends Component {
  view() {
    /**
     * @type {import('../states/DiscussionListState').default}
     */
    const state = this.attrs.state;

    const params = state.getParams();
    const isLoading = state.isInitialLoading() || state.isLoadingNext();

    let loading;

    if (isLoading) {
      loading = <LoadingIndicator />;
    } else if (state.hasNext()) {
      loading = (
        <Button className="Button" onclick={state.loadNext.bind(state)}>
          {app.translator.trans('core.forum.discussion_list.load_more_button')}
        </Button>
      );
    }

    const pages = this.shownPages(state);
    const hasRows = pages.some((discussions) => discussions.length);

    // An extension can hide everything loaded so far while there is more to load.
    if (!hasRows && (state.isEmpty() || !loading)) {
      const text = app.translator.trans('core.forum.discussion_list.empty_text');
      return (
        <div className="DiscussionList">
          <Placeholder text={text} />
        </div>
      );
    }

    return (
      <div
        className={classList('DiscussionList', { 'DiscussionList--searchResults': state.isSearchResults() })}
        role="feed"
        aria-busy={isLoading ? 'true' : 'false'}
      >
        {/* ARIA doesn't allow `feed` on a `ul`, and themes style the `ul` and `li`, so they stay, without a role. */}
        <ul role="none" className="DiscussionList-discussions">
          {/*
            One list, not one per page, or Mithril would recreate the rows after one that moves to another page.
            In an array of its own, so that an extension can add something without a key next to it.
          */}
          {[
            pages.flat().map((discussion, index) => (
              <li key={discussion.id()} data-id={discussion.id()} role="none">
                <DiscussionListItem discussion={discussion} params={params} feedPosition={index + 1} />
              </li>
            )),
          ]}
        </ul>
        <div className="DiscussionList-loadMore" role={loading ? 'article' : undefined}>
          {loading}
        </div>
      </div>
    );
  }

  /**
   * The discussions to show from each loaded page, in new arrays that are safe
   * to change. Each can only be listed once, as its row goes by its id.
   *
   * Pages are requested by offset, so when a new post moves a discussion up,
   * the next page can repeat some already listed. They are left out here and
   * not in the state, whose pages a list can work out its next offset from.
   *
   * @param {import('../states/DiscussionListState').default} state
   * @return {import('../../common/models/Discussion').default[][]}
   */
  shownPages(state) {
    const listed = new Set();

    return state.getPages().map((page) => page.items.filter((discussion) => !listed.has(discussion.id()) && listed.add(discussion.id())));
  }
}
