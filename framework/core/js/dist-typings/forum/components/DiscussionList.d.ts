/**
 * The `DiscussionList` component displays a list of discussions.
 *
 * ### Attrs
 *
 * - `state` A DiscussionListState object that represents the discussion lists's state.
 */
export default class DiscussionList extends Component<import("../../common/Component").ComponentAttrs, undefined> {
    constructor();
    view(): JSX.Element;
    /**
     * The discussions to show from each loaded page.
     *
     * Pages are requested by offset, and a new post moves its discussion to the
     * top. When it comes from below what is loaded, the next page starts with
     * discussions an earlier page already has, which are left out here. The
     * state's own pages stay whole: a list can work out its next offset from what
     * they hold.
     *
     * @param {import('../states/DiscussionListState').default} state
     * @return {import('../../common/models/Discussion').default[][]}
     */
    shownPages(state: import("../states/DiscussionListState").default): import("../../common/models/Discussion").default[][];
}
import Component from '../../common/Component';
