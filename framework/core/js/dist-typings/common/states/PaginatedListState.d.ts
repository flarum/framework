import type Model from '../Model';
import { type ApiQueryParamsPlural, type ApiResponsePlural } from '../Store';
import type Mithril from 'mithril';
export type SortMapItem = string | {
    sort: string;
    label: Mithril.Children;
};
export type SortMap = {
    [key: string]: SortMapItem;
};
export interface Page<TModel extends Model> {
    number: number;
    items: ApiResponsePlural<TModel> | TModel[];
    hasPrev?: boolean;
    hasNext?: boolean;
}
export interface PaginationLocation {
    page: number;
    startIndex?: number;
    endIndex?: number;
}
export interface PaginatedListParams {
    [key: string]: any;
}
export interface PaginatedListRequestParams extends Omit<ApiQueryParamsPlural, 'include'> {
    include?: string | string[];
}
export default abstract class PaginatedListState<T extends Model, P extends PaginatedListParams = PaginatedListParams> {
    /**
     * This value should not be relied upon when preloading an API document.
     * In those cases the pageSize should be taken from the meta information of the preloaded
     * document. Checkout `DiscussionListState.loadPage` for an example.
     */
    static DEFAULT_PAGE_SIZE: number;
    protected location: PaginationLocation;
    pageSize: number | null;
    totalItems: number | null;
    protected pages: Page<T>[];
    protected params: P;
    protected initialLoading: boolean;
    protected loadingPrev: boolean;
    protected loadingNext: boolean;
    protected loadingPage: boolean;
    /**
     * The in-flight background refresh, if any. Deliberately not part of the
     * `isLoading()` family: a revalidation is invisible by design, so exposing it
     * there would put the loading state back on screen.
     */
    protected revalidating: Promise<void> | null;
    /**
     * Incremented whenever the list is replaced (`goto()`, and so `refresh()`).
     * Requests remember the value they started under and discard their response
     * if it has changed, so a slow response for a previous filter cannot
     * overwrite the results of the current one.
     */
    protected generation: number;
    protected constructor(params?: P, page?: number, pageSize?: number | null);
    abstract get type(): string;
    clear(): void;
    loadPrev(): Promise<void>;
    loadNext(): Promise<void>;
    /**
     * A load that fails has already reported its error: the request did, while
     * rejecting (see `Application.request()`), or `loadPage()`. Callers that wait
     * for the result still see the rejection; this only stops one that doesn't,
     * such as a "Load more" button or a page's first load, from reporting it a
     * second time as an unhandled rejection.
     */
    protected errorShownByRequest<T>(promise: Promise<T>): Promise<T>;
    protected parseResults(pg: number, results: ApiResponsePlural<T>): void;
    /**
     * Whether the list's search query (`params.q`) holds any gambits, which
     * only the frontend can turn into API filters.
     */
    protected queryHasGambits(): boolean;
    /**
     * Take the API document the server preloaded into the page, if it is a list
     * of this state's type. Any other is left for the page it was meant for: a
     * list can load before that page does, such as when realtime reconnects.
     */
    protected preloadedResults(): ApiResponsePlural<T> | null;
    /**
     * Load a new page of results.
     */
    protected loadPage(page?: number): Promise<ApiResponsePlural<T>>;
    protected mutateRequestParams(params: ApiQueryParamsPlural, page: number): ApiQueryParamsPlural;
    /**
     * Get the parameters that should be passed in the API request.
     * Do not include page offset unless subclass overrides loadPage.
     *
     * @abstract
     * @see loadPage
     */
    protected requestParams(): PaginatedListRequestParams;
    /**
     * Update the `this.params` object, calling `refresh` if they have changed.
     * Use `requestParams` for converting `this.params` into API parameters
     *
     * @param newParams
     * @param page
     * @see requestParams
     */
    refreshParams(newParams: P, page: number): Promise<void>;
    refresh(page?: number): Promise<void>;
    /**
     * Reload the first page without taking the current results off screen.
     *
     * `refresh()` clears the list and shows the loading state before it asks the
     * API for anything, which is what you want when the reader has changed what
     * they are looking at: the old results are wrong, and showing them would be a
     * lie. It is the wrong shape for a background catch-up — a reconnected
     * websocket, a regained network — where what is on screen is still valid and
     * merely out of date. There, clearing first means the reader watches content
     * they already had disappear behind a spinner, and loses their scroll
     * position, to service a request they never made.
     *
     * This keeps the list rendered and swaps the results in when they arrive. A
     * failure resolves rather than rejecting: a background refresh that could not
     * complete should leave the reader exactly as they were, not blank the page.
     */
    revalidate(): Promise<void>;
    goto(page: number): Promise<void>;
    getPages(): Page<T>[];
    getLocation(): PaginationLocation;
    isLoading(): boolean;
    isInitialLoading(): boolean;
    isLoadingPrev(): boolean;
    isLoadingNext(): boolean;
    /**
     * Returns true when the number of items across all loaded pages is not 0.
     *
     * @see isEmpty
     */
    hasItems(): boolean;
    /**
     * Returns true when there aren't any items *and* the state has already done its initial loading.
     * If you want to know whether there are items regardless of load state, use `hasItems()` instead
     *
     * @see hasItems
     */
    isEmpty(): boolean;
    hasPrev(): boolean;
    hasNext(): boolean;
    /**
     * Stored state parameters.
     */
    getParams(): P;
    protected getNextPageNumber(): number;
    protected getPrevPageNumber(): number;
    protected paramsChanged(newParams: P): boolean;
    protected getAllItems(): T[];
    /**
     * In the last request, has the user searched for a model?
     */
    isSearchResults(): boolean;
    push(model: T): void;
    getSort(): string;
    sortMap(): SortMap;
    sortValue(sort: SortMapItem): string | undefined;
    currentSort(): string | undefined;
    changeSort(sort: string): void;
    changeFilter(key: string, value: any): void;
    remove(model: T): void;
}
