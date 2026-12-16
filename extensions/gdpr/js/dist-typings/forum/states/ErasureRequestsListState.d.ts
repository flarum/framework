import PaginatedListState from 'flarum/common/states/PaginatedListState';
import type ErasureRequest from '../../common/models/ErasureRequest';
export default class ErasureRequestsListState extends PaginatedListState<ErasureRequest> {
    constructor();
    get type(): string;
    /**
     * Load the requests, again if any are waiting: another moderator may have
     * handled one since.
     */
    load(): Promise<void>;
}
