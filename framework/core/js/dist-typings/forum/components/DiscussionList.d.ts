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
    shownPages(state: import("../states/DiscussionListState").default): import("../../common/models/Discussion").default[][];
}
import Component from '../../common/Component';
